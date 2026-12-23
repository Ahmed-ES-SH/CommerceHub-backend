<?php

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\StripeGateway;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

/*
 * `POST /api/orders/{number}/abandon` (US-CHK-04 AC2): the shopper gives up an unpaid order. The
 * payment page closes before the stock is released, and a payment that comes first always wins.
 */

/**
 * Runs the closure when Stripe is asked, exactly once, to close a payment page.
 *
 * @param  Closure(ExpireSessionRequest): void  $answer
 */
function whenStripeClosesThePage(Closure $answer): void
{
    test()->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('expireCheckoutSession')->once()->andReturnUsing($answer));
}

function expectNoStripeCall(): void
{
    test()->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldNotReceive('expireCheckoutSession'));
}

describe('US5 AC1 abandon an unpaid order', function () {
    it('closes the payment page first, outside a transaction, then expires the order and releases its stock', function () {
        $order = reservedOrder();
        // RefreshDatabase wraps the test in a transaction, so "outside" is the level seen here.
        $outsideLevel = DB::transactionLevel();
        $seen = [];
        whenStripeClosesThePage(function (ExpireSessionRequest $request) use ($order, &$seen): void {
            $seen = [$request->checkoutSessionId, $order->fresh()->status, DB::transactionLevel()];
        });
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")
            ->assertOk()
            ->assertJsonPath('data.number', $order->number)
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.payment_status', 'unpaid')
            ->assertJsonPath('data.checkout_url', null)
            ->assertJsonPath('data.history.0.reason', 'CUSTOMER_ABANDONED')
            ->assertJsonCount(1, 'data.items');

        expect($seen)->toBe([$order->stripe_checkout_session_id, OrderStatus::PendingPayment, $outsideLevel]);
        expect(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(5)->reserved->toBe(0);
        expect(OrderStatusChange::query()->sole())
            ->reason->toBe(OrderStatusReason::CustomerAbandoned)
            ->actor_type->toBe(OrderActorType::Customer)
            ->actor_id->toBe($order->user_id);
    });

    it('expires an order that never got a payment page without calling Stripe', function () {
        $order = reservedOrder(['stripe_checkout_session_id' => null, 'checkout_url' => null]);
        expectNoStripeCall();
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")->assertOk()->assertJsonPath('data.status', 'expired');
    });

    it('closes a payment page that was saved after the order was read without one', function () {
        $order = reservedOrder(['stripe_checkout_session_id' => null, 'checkout_url' => null]);
        $outsideLevel = DB::transactionLevel();
        $levels = [];
        $closedPages = recordClosedPages(function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });
        // StartCheckout saves the page after this request has read the order and before it locks it.
        $isSaved = false;
        DB::beforeStartingTransaction(function () use ($order, &$isSaved): void {
            if (! $isSaved) {
                $isSaved = true;
                Order::query()->whereKey($order->id)->update(['stripe_checkout_session_id' => 'cs_saved_late']);
            }
        });
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")->assertOk()->assertJsonPath('data.status', 'expired');

        expect($closedPages->getArrayCopy())->toBe(['cs_saved_late'])
            ->and($levels)->toBe([$outsideLevel])
            ->and(OrderStatusChange::query()->count())->toBe(1);
    });

    it('returns 200 and changes nothing the second time', function () {
        $order = reservedOrder();
        whenStripeClosesThePage(fn () => null);
        Sanctum::actingAs($order->user);
        $first = $this->postJson("/api/orders/{$order->number}/abandon")->assertOk();

        $second = $this->postJson("/api/orders/{$order->number}/abandon")->assertOk();

        expect($second->json())->toBe($first->json())
            ->and(InventoryMovement::query()->where('type', InventoryMovementType::Release)->count())->toBe(1);
    });

    it('returns 200 and releases the stock once when the order expires while Stripe closes the page', function () {
        $order = reservedOrder();
        whenStripeClosesThePage(fn () => app(ExpireOrder::class)->handle($order->fresh(), OrderStatusReason::SessionExpired));
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")->assertOk()->assertJsonPath('data.status', 'expired');

        expect(OrderStatusChange::query()->sole()->reason)->toBe(OrderStatusReason::SessionExpired)
            ->and(InventoryMovement::query()->where('type', InventoryMovementType::Release)->count())->toBe(1);
    });

    it('returns 502 and keeps the order waiting when Stripe does not answer', function () {
        $order = reservedOrder();
        whenStripeClosesThePage(fn () => throw new PaymentProviderUnavailable);
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")
            ->assertStatus(502)
            ->assertJsonPath('code', 'PAYMENT_PROVIDER_UNAVAILABLE');

        expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
            ->and(ProductVariant::query()->find($order->items()->value('variant_id'))->reserved)->toBe(2);
    });
});

describe('US5 AC2 the payment wins', function () {
    it('returns 409 ORDER_ALREADY_PAID when the shopper has paid but the webhook has not arrived', function () {
        $order = reservedOrder();
        whenStripeClosesThePage(fn (ExpireSessionRequest $request) => throw new CheckoutSessionCompleted($request->orderNumber));
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")
            ->assertConflict()
            ->assertJsonPath('code', 'ORDER_ALREADY_PAID')
            ->assertJsonPath('details', ['order_number' => $order->number]);

        expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
            ->and(ProductVariant::query()->find($order->items()->value('variant_id'))->reserved)->toBe(2);
    });

    it('returns 409 ORDER_ALREADY_PAID when the payment is confirmed right after Stripe closed the page', function () {
        $order = reservedOrder();
        whenStripeClosesThePage(fn () => ProcessPaymentEvent::dispatchSync(PaymentEvent::factory()->checkoutCompleted($order)->create()));
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")
            ->assertConflict()
            ->assertJsonPath('code', 'ORDER_ALREADY_PAID')
            ->assertJsonPath('details', ['order_number' => $order->number]);

        expect($order->fresh())->status->toBe(OrderStatus::Confirmed)->payment_status->toBe(PaymentStatus::Paid);
        expect(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(3)->reserved->toBe(0);
    });

    it('returns 409 without calling Stripe for an order that can no longer be abandoned', function (Closure $makeOrder, string $code, bool $namesOrder) {
        $order = $makeOrder();
        expectNoStripeCall();
        Sanctum::actingAs($order->user);

        $this->postJson("/api/orders/{$order->number}/abandon")
            ->assertConflict()
            ->assertJsonPath('code', $code)
            ->assertJsonPath('details.order_number', $namesOrder ? $order->number : null);

        expect($order->fresh()->getAttributes())->toBe($order->getAttributes());
    })->with([
        'confirmed' => [fn () => Order::factory()->paid()->create(['stripe_checkout_session_id' => 'cs_test_1'])->fresh(), 'ORDER_ALREADY_PAID', true],
        'cancelled' => [fn () => Order::factory()->paid()->create([
            'stripe_checkout_session_id' => 'cs_test_1',
            'status' => OrderStatus::Cancelled,
            'payment_status' => PaymentStatus::RefundPending,
            'cancelled_at' => now(),
            'refund_requested_at' => now(),
        ])->fresh(), 'ILLEGAL_TRANSITION', false],
    ]);
});

describe('abandon access', function () {
    it('returns 404 for another shopper\'s order and leaves it alone', function () {
        $othersOrder = reservedOrder();
        expectNoStripeCall();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/orders/{$othersOrder->number}/abandon")
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($othersOrder->fresh()->status)->toBe(OrderStatus::PendingPayment);
    });

    it('FR-042 returns 429 for the 11th request in a minute, counted together with starting a checkout', function () {
        Sanctum::actingAs(User::factory()->create());

        foreach (range(1, 9) as $attempt) {
            $this->postJson('/api/orders/CH-999999/abandon')->assertNotFound();
        }

        $this->postJson('/api/checkout/no-such-store')->assertUnprocessable();
        $this->postJson('/api/orders/CH-999999/abandon')->assertTooManyRequests();
    });

    it('returns 401 without a token', function () {
        $this->postJson('/api/orders/CH-000001/abandon')->assertUnauthorized();
    });
});
