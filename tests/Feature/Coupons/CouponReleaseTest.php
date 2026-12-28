<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Jobs\ExpireSuspendedStoreOrder;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery\MockInterface;

/*
 * When a coupon's use comes back (FR-035): an order that ends unpaid gives it back once, any other
 * ending keeps it. Each coupon is also held by another shopper's paid order, so a use given back
 * twice would show.
 */

function couponAlsoHeldElsewhere(?Store $store = null): Coupon
{
    return couponHeldByAPaidOrder($store ?? Store::factory()->sellable()->create(), attributes: ['code' => 'KILN10']);
}

/**
 * reservedOrder() of the coupon's store, holding one of its uses.
 */
function pendingOrderHolding(Coupon $coupon): Order
{
    $order = reservedOrder(['store_id' => $coupon->store_id, 'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);
    $coupon->increment('used_count');

    return $order;
}

describe('US5 FR-030 unpaid endings with a coupon', function () {
    it('gives the use back once, and the code can be used again', function (Closure $end) {
        $coupon = couponAlsoHeldElsewhere();
        $order = pendingOrderHolding($coupon);

        $end($order);
        $end($order);

        expect($order->fresh()->status)->toBe(OrderStatus::Expired);
        expectCouponUses($coupon, 1);
        fakeStripeSessions();
        onNewDevice($order->user);
        checkOutWithCode($coupon->store, 'KILN10')->assertCreated();
        expectCouponUses($coupon, 2);
    })->with([
        'the payment page expired' => [fn (Order $order) => deliverSessionEvent($order, 'checkout.session.expired', 'evt_'.Str::random(12))],
        'a delayed payment failed' => [fn (Order $order) => deliverSessionEvent($order, 'checkout.session.async_payment_failed', 'evt_'.Str::random(12))],
        'the shopper abandoned it' => [function (Order $order): void {
            recordClosedPages();
            onNewDevice($order->user)->postJson("/api/orders/{$order->number}/abandon")->assertOk();
        }],
        'the job of a suspended store ended it' => [function (Order $order): void {
            recordClosedPages();
            ExpireSuspendedStoreOrder::dispatchSync($order);
        }],
        'the safety net found it unpaid' => [function (Order $order): void {
            recordClosedPages();
            test()->travel(1)->hours();
            Artisan::call('orders:expire-stale');
        }],
    ]);

    it('gives the use back once when the payment page cannot be opened', function () {
        [, $store] = shopperAtCheckout();
        $coupon = couponAlsoHeldElsewhere($store);
        $this->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createCheckoutSession')->once()->andThrow(new PaymentProviderUnavailable));

        checkOutWithCode($store, 'KILN10')->assertStatus(502);
        $order = Order::query()->where('status', OrderStatus::Expired)->sole();
        app(ExpireOrder::class)->handle($order, reason: null);

        expectCouponUses($coupon, 1);
        fakeStripeSessions();
        checkOutWithCode($store, 'KILN10')->assertCreated();
        expectCouponUses($coupon, 2);
    });

    it('ends the order and reports a use count that is already zero', function () {
        Exceptions::fake();
        $coupon = couponAlsoHeldElsewhere();
        $order = pendingOrderHolding($coupon);
        Coupon::query()->whereKey($coupon->id)->update(['used_count' => 0]);
        recordClosedPages();

        onNewDevice($order->user)->postJson("/api/orders/{$order->number}/abandon")->assertOk();

        expect($order->fresh()->status)->toBe(OrderStatus::Expired)
            ->and($coupon->fresh()->used_count)->toBe(0)
            ->and(InventoryMovement::query()->where('order_id', $order->id)->sum('reserved_delta'))->toEqual(0);
        Exceptions::assertReported(fn (RuntimeException $exception): bool => str_contains($exception->getMessage(), 'no use left to give back'));
    });
});

describe('FR-035 endings that keep the use', function () {
    it('never gives back the use of a cancelled order', function (Closure $cancel) {
        Queue::fake([RefundOrder::class]);
        $coupon = couponAlsoHeldElsewhere();
        $order = pendingOrderHolding($coupon);

        $cancel($order);

        expect($order->fresh()->status)->toBe(OrderStatus::Cancelled);
        expectCouponUses($coupon, 2);
        onNewDevice($order->user)->getJson("/api/checkout/{$coupon->store->slug}/quote?coupon=KILN10")
            ->assertOk()
            ->assertJsonPath('data.coupon.reason', 'used');
    })->with([
        'a payment of a wrong amount' => [fn (Order $order) => deliverPaidSession($order, sessionChanges: ['amount_total' => 1])],
        'cancelled after the payment' => [function (Order $order): void {
            deliverPaidSession($order);
            onNewDevice($order->user)->postJson("/api/orders/{$order->number}/cancel")->assertOk();
            // The payment emptied the cart.
            CartItem::factory()->create(['user_id' => $order->user_id, 'variant_id' => $order->items()->value('variant_id')]);
        }],
    ]);

    it('gives back nothing for a late payment after the code was used again', function () {
        Queue::fake([RefundOrder::class]);
        $coupon = couponAlsoHeldElsewhere();
        $lateOrder = pendingOrderHolding($coupon);
        recordClosedPages();
        onNewDevice($lateOrder->user)->postJson("/api/orders/{$lateOrder->number}/abandon")->assertOk();
        fakeStripeSessions();
        checkOutWithCode($coupon->store, 'KILN10')->assertCreated();
        // The webhook needs the real gateway, to verify Stripe's signature.
        $this->app->forgetInstance(StripeGateway::class);

        deliverPaidSession($lateOrder);

        expect($lateOrder->fresh())->status->toBe(OrderStatus::Expired)->payment_status->toBe(PaymentStatus::RefundPending);
        expectCouponUses($coupon, 2);
    });
});
