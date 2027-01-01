<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/DemoResetHelpers.php';

/*
 * What the demo logins ordered outside the demo store (US-DEMO-03): in a sample store the reset takes
 * it back as if it had never been ordered, and a real seller's store keeps it.
 */

const SampleStock = 10;

/**
 * A store like the seven sample ones: its owner is seeded, and it is not the demo store.
 */
function sampleStore(): Store
{
    return Store::factory()->sellable()->for(User::factory()->demo(), 'owner')->create();
}

/**
 * An order of 2 units as checkout leaves it: reserved, with a coupon of the store and an open page. The
 * variant's stock is a recorded movement, as the sample catalogue's is. The coupon also has another
 * shopper's use, which a use given back twice would take.
 */
function orderWithStockAndCoupon(Store $store, User $buyer): Order
{
    $variant = ProductVariant::factory()->for(Product::factory()->for($store)->active())->create();
    app(AdjustStock::class)->handle($variant, SampleStock, 'Initial stock', $store->owner);
    $coupon = Coupon::factory()->for($store)->create(['used_count' => 2]);
    $order = orderAtOpenPage($store, ['user_id' => $buyer->id, 'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);
    OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => 2]);
    app(ReserveStock::class)->handle($order, OrderActorType::Customer, $buyer->id);

    return $order->refresh();
}

function paySampleOrder(Order $order, int $paidCents = 12900): Order
{
    deliverPaidSession($order, "evt_paid_{$order->id}", ['amount_total' => $paidCents, 'payment_intent' => "pi_{$order->id}"]);

    return $order->refresh();
}

function cancelSampleOrder(Order $order): Order
{
    return app(CancelPaidOrder::class)->handle(paySampleOrder($order), OrderActorType::Customer, $order->user_id);
}

function refundSampleOrder(Order $order): void
{
    deliverStripeEvent('refund.updated', "evt_refund_{$order->id}", [
        'id' => "re_{$order->id}", 'object' => 'refund', 'amount' => 12900, 'currency' => 'usd', 'status' => 'succeeded',
        'payment_intent' => cancelSampleOrder($order)->stripe_payment_intent_id, 'metadata' => ['order_id' => (string) $order->id],
    ]);
}

/**
 * Everything a sample store's order touches, as it is now.
 *
 * @return array<string, int>
 */
function leftInStore(Store $store): array
{
    $variant = ProductVariant::query()->where('store_id', $store->id)->sole();
    $movements = InventoryMovement::query()->where('variant_id', $variant->id);

    return [
        'orders' => $store->orders()->count(),
        'on hand' => $variant->on_hand,
        'reserved' => $variant->reserved,
        'on hand by movements' => (int) $movements->sum('on_hand_delta'),
        'reserved by movements' => (int) $movements->sum('reserved_delta'),
        'coupon uses' => (int) Coupon::query()->where('store_id', $store->id)->sum('used_count'),
        'balance' => (int) $store->ledgerEntries()->sum('amount_cents'),
    ];
}

beforeEach(function () {
    prepareDemo();
    $this->sample = sampleStore();
    $this->customer = User::factory()->demo(DemoRole::Customer)->create(['email' => 'customer@commercehub.test']);
});

it('takes back a demo login\'s order in a sample store, whatever became of it, and only once', function () {
    Queue::fake([RefundOrder::class, RevalidateStorefront::class]);
    // What becomes of each order before the reset, in a sample store of its own.
    $lives = [
        'waiting at its open page' => fn (Order $order) => $order,
        'paid on Stripe, not confirmed yet' => fn (Order $order) => $order,
        'waiting long after its time' => fn (Order $order) => $order->update(['reserved_until' => now()->subHours(2)]),
        'expired' => fn (Order $order) => app(ExpireOrder::class)->handle($order, OrderStatusReason::SessionExpired),
        'paid' => fn (Order $order) => paySampleOrder($order),
        'delivered' => fn (Order $order) => advanceDelivery(paySampleOrder($order), FulfillmentStatus::Delivered),
        'cancelled and restocked, its refund still waiting' => fn (Order $order) => cancelSampleOrder($order),
        'cancelled and refunded' => fn (Order $order) => refundSampleOrder($order),
        'paid a wrong amount, so cancelled and released' => fn (Order $order) => paySampleOrder($order, paidCents: 100),
    ];
    $stores = array_map(fn (): Store => sampleStore(), $lives);
    $orders = array_map(fn (Store $store): Order => orderWithStockAndCoupon($store, $this->customer), $stores);
    $paidPage = $orders['paid on Stripe, not confirmed yet']->stripe_checkout_session_id;
    fakeResetStripe(fn (ExpireSessionRequest $request) => $request->checkoutSessionId === $paidPage
        ? throw new CheckoutSessionCompleted($request->orderNumber)
        : null);
    array_walk($lives, fn (Closure $live, string $name) => $live($orders[$name]));
    $asBeforeTheOrders = array_map(fn (): array => [
        'orders' => 0, 'on hand' => SampleStock, 'reserved' => 0, 'on hand by movements' => SampleStock,
        'reserved by movements' => 0, 'coupon uses' => 1, 'balance' => 0,
    ], $lives);

    $this->artisan('demo:reset')->assertSuccessful();
    expect(array_map(leftInStore(...), $stores))->toBe($asBeforeTheOrders);

    $this->artisan('demo:reset')->assertSuccessful();
    expect(array_map(leftInStore(...), $stores))->toBe($asBeforeTheOrders);

    foreach ($stores as $store) {
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
    }
});

it('keeps a shopper\'s order in a sample store and a demo login\'s order in a real seller\'s store', function () {
    $stripe = fakeResetStripe();
    paySampleOrder(orderWithStockAndCoupon($this->sample, User::factory()->create()));
    $real = Store::factory()->sellable()->create();
    orderWithStockAndCoupon($real, $this->customer);
    $stores = [$this->sample->id, $real->id];
    $rows = fn (): array => array_map(
        fn (string $table): array => DB::table($table)->whereIn('store_id', $stores)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
        ['orders', 'order_items', 'vendor_ledger_entries', 'inventory_movements', 'product_variants', 'coupons'],
    );
    $before = $rows();

    $this->artisan('demo:reset')->assertSuccessful();

    expect($stripe->closedPages)->toBe([])
        ->and($rows())->toBe($before);
});
