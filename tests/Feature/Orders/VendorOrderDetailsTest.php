<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * `GET /api/vendor/orders/{number}` (US-ORD-01): one order of the store with its money and its place
 * among the store's orders.
 */

function showSellerOrder(Order $order): TestResponse
{
    Sanctum::actingAs($order->store->owner);

    return test()->getJson("/api/vendor/orders/{$order->number}");
}

describe('seller order details', function () {
    it('returns the order with its customer, lines, address, history, money and neighbours', function () {
        $this->freezeSecond();
        $store = Store::factory()->sellable()->create();
        $customer = User::factory()->create(['name' => 'Mona Adel']);
        $order = Order::factory()->paid()->for($store)->for($customer)->create([
            'created_at' => '2026-03-01 09:00:00',
            'fulfillment_status' => FulfillmentStatus::Delivered,
            'paid_at' => '2026-03-01 10:00:00',
            'shipped_at' => '2026-03-02 10:00:00',
            'delivered_at' => '2026-03-03 10:00:00',
            'shipping_address' => [...shippingAddress(), 'line2' => 'Flat 4', 'state' => 'Giza', 'phone' => '+20100'],
        ]);
        $item = OrderItem::factory()->for($order)->create([
            'product_name' => 'Hoodie', 'variant_label' => 'M', 'sku' => 'HOOD-M', 'unit_price_cents' => 5000, 'quantity' => 2,
        ]);
        $change = OrderStatusChange::factory()->for($order)->create(['actor_type' => OrderActorType::Customer, 'actor_id' => $customer->id]);
        VendorLedgerEntry::factory()->saleCredit($order)->create(['amount_cents' => 12400, 'available_at' => '2026-03-08 10:00:00']);
        $older = Order::factory()->for($store)->create(['created_at' => '2026-02-01 10:00:00']);
        $newer = Order::factory()->for($store)->create(['created_at' => '2026-04-01 10:00:00']);

        showSellerOrder($order)
            ->assertOk()
            ->assertExactJson(['data' => [
                'number' => $order->number,
                'created_at' => '2026-03-01T09:00:00+00:00',
                'status' => 'confirmed',
                'payment_status' => 'paid',
                'fulfillment_status' => 'delivered',
                'subtotal_cents' => 10000,
                'discount_cents' => 0,
                'shipping_cents' => 1500,
                'tax_cents' => 1400,
                'grand_total_cents' => 12900,
                'coupon_code' => null,
                'paid_at' => '2026-03-01T10:00:00+00:00',
                'refunded_at' => null,
                'shipped_at' => '2026-03-02T10:00:00+00:00',
                'delivered_at' => '2026-03-03T10:00:00+00:00',
                'items' => [[
                    'product_id' => $item->variant->product_id,
                    'variant_id' => $item->variant_id,
                    'product_name' => 'Hoodie',
                    'product_slug' => $item->variant->product->slug,
                    'variant_label' => 'M',
                    'sku' => 'HOOD-M',
                    'unit_price_cents' => 5000,
                    'quantity' => 2,
                    'line_total_cents' => 10000,
                    'image' => null,
                ]],
                'shipping_address' => [
                    'recipient_name' => 'Mona Adel', 'line1' => '1 Nile St', 'line2' => 'Flat 4', 'city' => 'Cairo',
                    'state' => 'Giza', 'postal_code' => '11511', 'country' => 'EG', 'phone' => '+20100',
                ],
                'history' => [[
                    'id' => $change->id, 'save_id' => $change->id, 'axis' => 'status', 'from' => null, 'to' => 'pending_payment',
                    'actor_type' => 'customer', 'reason' => null, 'at' => now()->toIso8601String(),
                ]],
                'customer_name' => 'Mona Adel',
                'platform_fee_cents' => 500,
                'fee_base_cents' => 10000,
                'vendor_share_cents' => 12400,
                'available_at' => '2026-03-08T10:00:00+00:00',
                'reversed_share_cents' => null,
                'reversed_at' => null,
                'restocked_at' => null,
                'newer_number' => $newer->number,
                'older_number' => $older->number,
            ]]);
    });

    it('sends the money and stock dates that fit what happened to the payment', function (
        Closure $makeOrder,
        ?string $paidAt,
        ?string $availableAt,
        ?int $reversedShare,
        string $reversalDates,
    ) {
        Queue::fake([RefundOrder::class, RevalidateStorefront::class]);
        $this->travelTo('2026-03-10 12:00:00');
        $order = $makeOrder();

        showSellerOrder($order)
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->whereAll([
                    'data.vendor_share_cents' => 12400,
                    'data.paid_at' => $paidAt,
                    'data.available_at' => $availableAt,
                    'data.reversed_share_cents' => $reversedShare,
                ])
                // The database's clock writes these two.
                ->whereType('data.reversed_at', $reversalDates)
                ->whereType('data.restocked_at', $reversalDates)
                ->etc());
    })->with([
        'unpaid' => [fn () => reservedOrder(), null, null, null, 'null'],
        'paid' => [fn () => paidOrder(), '2026-03-10T12:00:00+00:00', '2026-03-17T12:00:00+00:00', null, 'null'],
        'cancelled' => [
            fn () => tap(paidOrder(), fn (Order $order) => app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $order->user_id)),
            '2026-03-10T12:00:00+00:00', '2026-03-17T12:00:00+00:00', 12400, 'string',
        ],
        'paid a wrong amount' => [
            fn () => tap(reservedOrder(), fn (Order $order) => deliverPaidSession($order, sessionChanges: ['amount_total' => 100])),
            '2026-03-10T12:00:00+00:00', null, null, 'null',
        ],
    ]);

    it('hides a real customer\'s name and address from the demo seller', function () {
        $order = Order::factory()
            ->for(Store::factory()->sellable()->for(User::factory()->demo(DemoRole::Vendor), 'owner'))
            ->for(User::factory()->state(['name' => 'Omar Khaled']))
            ->create(['shipping_address' => [...shippingAddress(), 'recipient_name' => 'Sara Ali', 'phone' => '+20100']]);

        showSellerOrder($order)
            ->assertOk()
            ->assertJsonPath('data.customer_name', 'O••• K•••')
            ->assertJsonPath('data.shipping_address', [
                'recipient_name' => 'S••• A•••', 'line1' => null, 'line2' => null, 'city' => 'Cairo',
                'state' => null, 'postal_code' => null, 'country' => 'EG', 'phone' => null,
            ]);
    });

    it('runs the same number of queries for one item and for four', function () {
        $queriesFor = function (int $itemCount): int {
            $order = Order::factory()->paid()->create();
            OrderItem::factory()->count($itemCount)->for($order)->create();
            VendorLedgerEntry::factory()->saleCredit($order)->create();
            Sanctum::actingAs($order->store->owner);

            DB::flushQueryLog();
            DB::enableQueryLog();
            test()->getJson("/api/vendor/orders/{$order->number}")->assertOk()->assertJsonCount($itemCount, 'data.items');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        expect($queriesFor(4))->toBe($queriesFor(1));
    });
});

describe('the orders next to one', function () {
    it('names the store\'s orders placed just after and just before, the higher id being newer between equal times', function (
        string $shown,
        ?string $newer,
        ?string $older,
    ) {
        $store = Store::factory()->sellable()->create();
        $orders = [
            'oldest' => Order::factory()->expired()->for($store)->create(['created_at' => '2026-03-01 10:00:00']),
            'equal, lower id' => Order::factory()->paid()->for($store)->create(['created_at' => '2026-03-02 10:00:00']),
            'equal, higher id' => Order::factory()->for($store)->create(['created_at' => '2026-03-02 10:00:00']),
            'newest' => Order::factory()->paid()->for($store)->create(['created_at' => '2026-03-03 10:00:00']),
        ];

        // Another store's orders in the same span are never a neighbour.
        foreach (['2026-02-28', '2026-03-01 12:00:00', '2026-03-02 10:00:00', '2026-03-04'] as $time) {
            Order::factory()->create(['created_at' => $time]);
        }

        showSellerOrder($orders[$shown])
            ->assertOk()
            ->assertJsonPath('data.newer_number', $newer === null ? null : $orders[$newer]->number)
            ->assertJsonPath('data.older_number', $older === null ? null : $orders[$older]->number);
    })->with([
        'the newest' => ['newest', null, 'equal, higher id'],
        'the higher id of equal times' => ['equal, higher id', 'newest', 'equal, lower id'],
        'the lower id of equal times' => ['equal, lower id', 'equal, higher id', 'oldest'],
        'the oldest' => ['oldest', 'equal, lower id', null],
    ]);
});

it('returns 404 for another store\'s order', function () {
    $othersOrder = Order::factory()->create();
    Sanctum::actingAs(Store::factory()->sellable()->create()->owner);

    $this->getJson("/api/vendor/orders/{$othersOrder->number}")
        ->assertNotFound()
        ->assertJsonPath('code', 'NOT_FOUND');
});
