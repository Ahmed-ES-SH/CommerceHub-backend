<?php

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Fluent\AssertableJson;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * `GET /api/vendor/orders` (US-ORD-01 AC1): the store's orders, their filters and search, and what the
 * answer says about all of them.
 */

function listSellerOrders(Store $store, string $query = ''): TestResponse
{
    Sanctum::actingAs($store->owner);

    return test()->getJson('/api/vendor/orders'.$query);
}

/**
 * An order of the store with one line.
 *
 * @param  array<string, mixed>  $attributes
 */
function sellerOrder(Store $store, array $attributes = [], ?User $customer = null): Order
{
    $order = Order::factory()->for($store)->for($customer ?? User::factory())->create($attributes);
    OrderItem::factory()->for($order)->create();

    return $order;
}

/**
 * The attributes of an order in the states a seller meets.
 *
 * @return array<string, array<string, mixed>>
 */
function sellerOrderStates(): array
{
    $paid = ['status' => OrderStatus::Confirmed, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now()];
    $cancelled = ['status' => OrderStatus::Cancelled, 'paid_at' => now()];
    $expired = ['status' => OrderStatus::Expired];

    return [
        'waiting' => [],
        'to prepare' => $paid,
        'processing' => [...$paid, 'fulfillment_status' => FulfillmentStatus::Processing],
        'shipped' => [...$paid, 'fulfillment_status' => FulfillmentStatus::Shipped],
        'delivered' => [...$paid, 'fulfillment_status' => FulfillmentStatus::Delivered],
        'expired' => $expired,
        'expired, refunding' => [...$expired, 'payment_status' => PaymentStatus::RefundPending, 'paid_at' => now()],
        'cancelled, refunding' => [...$cancelled, 'payment_status' => PaymentStatus::RefundPending],
        'cancelled, refunded' => [...$cancelled, 'payment_status' => PaymentStatus::Refunded, 'refunded_at' => now()],
    ];
}

describe('seller order list', function () {
    it('sends a row with its customer, city, units and first line, also as the order to prepare next', function () {
        $this->freezeSecond();
        config(['commerce.image.disk' => 'public', 'filesystems.disks.public.url' => 'https://img.test']);
        $store = Store::factory()->sellable()->create();
        $order = Order::factory()->paid()->for($store)
            ->for(User::factory()->state(['name' => 'Mona Adel']))
            ->create(['shipping_address' => shippingAddress()]);
        $firstLine = OrderItem::factory()->for($order)->create(['product_name' => 'Hoodie', 'quantity' => 2]);
        OrderItem::factory()->for($order)->create(['product_name' => 'Mug', 'quantity' => 3]);
        $photo = ProductImage::factory()->for($firstLine->variant->product)->create(['alt_text' => 'A grey hoodie']);
        $row = [
            'number' => $order->number,
            'created_at' => now()->toIso8601String(),
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'fulfillment_status' => 'unfulfilled',
            'customer_name' => 'Mona Adel',
            'ship_city' => 'Cairo',
            'grand_total_cents' => 12900,
            'item_count' => 5,
            'first_item' => [
                'product_name' => 'Hoodie',
                'image' => ['urls' => [
                    '400' => "https://img.test/{$photo->object_key}_400.webp",
                    '800' => "https://img.test/{$photo->object_key}_800.webp",
                    '1600' => "https://img.test/{$photo->object_key}_1600.webp",
                ], 'alt_text' => 'A grey hoodie'],
            ],
        ];

        listSellerOrders($store)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJson(fn (AssertableJson $json) => $json->where('data.0', $row)->where('meta.next_to_prepare', $row)->etc());
    });

    it('lists only the orders that pass every filter and the search', function (string $query, array $expected) {
        $store = Store::factory()->sellable()->create();
        $mona = User::factory()->create(['name' => 'Mona Adel']);
        $numbers = [];

        foreach (sellerOrderStates() as $state => $attributes) {
            $customer = in_array($state, ['shipped', 'cancelled, refunded'], true) ? $mona : null;
            $numbers[$state] = sellerOrder($store, $attributes, $customer)->number;
        }

        $response = listSellerOrders($store, $query);

        $response->assertOk()->assertJsonPath('meta.total', count($expected));
        expect($response->json('data.*.number'))->toEqualCanonicalizing(array_map(fn (string $state) => $numbers[$state], $expected));
    })->with([
        'status' => ['?status=cancelled', ['cancelled, refunding', 'cancelled, refunded']],
        'payment status' => ['?payment_status=refund_pending', ['expired, refunding', 'cancelled, refunding']],
        'delivery step' => ['?fulfillment_status=shipped', ['shipped']],
        'two statuses' => ['?status=cancelled&payment_status=refund_pending', ['cancelled, refunding']],
        'a status and the search' => ['?status=confirmed&q=mona', ['shipped']],
    ]);

    it('finds orders by number or customer name, ignoring case and taking wildcards literally', function (string $search, string $found) {
        $store = Store::factory()->sellable()->create();
        $numbers = array_map(
            fn (string $name) => sellerOrder($store, customer: User::factory()->create(['name' => $name]))->number,
            ['plain' => 'Mona Adel', 'percent' => '100% Cotton', 'underscore' => 'Desk_Lamp', 'backslash' => 'Black\\White'],
        );
        $term = $search === 'number' ? strtolower($numbers['plain']) : $search;

        listSellerOrders($store, '?q='.urlencode($term))
            ->assertOk()
            ->assertJsonPath('data.*.number', [$numbers[$found]]);
    })->with([
        'order number' => ['number', 'plain'],
        'part of the name' => ['na AD', 'plain'],
        'percent sign' => ['%', 'percent'],
        'underscore' => ['_', 'underscore'],
        'backslash' => ['\\', 'backslash'],
    ]);

    it('hides a real customer\'s name from the demo seller, also from the search', function () {
        $store = Store::factory()->sellable()->for(User::factory()->demo(DemoRole::Vendor), 'owner')->create();
        $real = sellerOrder($store, sellerOrderStates()['to prepare'], User::factory()->create(['name' => 'Omar Khaled']));
        $seeded = sellerOrder($store, customer: User::factory()->demo()->create(['name' => 'Omar Adel']));

        listSellerOrders($store, '?q=omar')
            ->assertOk()
            ->assertJsonPath('data.*.number', [$seeded->number])
            ->assertJsonPath('data.0.customer_name', 'Omar Adel')
            ->assertJsonPath('meta.next_to_prepare.number', $real->number)
            ->assertJsonPath('meta.next_to_prepare.customer_name', 'O••• K•••');
    });
});

describe('seller order list sorting and pages', function () {
    it('lists the newest first, the higher id first between equal times, unless another sort is asked', function (string $query, array $expected) {
        $store = Store::factory()->sellable()->create();
        $numbers = array_map(
            fn (array $row) => sellerOrder($store, [
                'created_at' => $row[0], 'subtotal_cents' => $row[1], 'shipping_cents' => 0, 'tax_cents' => 0, 'grand_total_cents' => $row[1],
            ])->number,
            [
                'earlier, lower id' => ['2026-03-01 10:00:00', 7000],
                'newest' => ['2026-03-02 10:00:00', 9000],
                'earlier, higher id' => ['2026-03-01 10:00:00', 5000],
            ],
        );

        listSellerOrders($store, $query)
            ->assertOk()
            ->assertJsonPath('data.*.number', array_map(fn (string $name) => $numbers[$name], $expected))
            ->assertJsonPath('meta.total', 3);
    })->with([
        'first page' => ['?per_page=2', ['newest', 'earlier, higher id']],
        'last page' => ['?per_page=2&page=2', ['earlier, lower id']],
        'past the last page' => ['?per_page=2&page=3', []],
        'lowest total first' => ['?sort=lowest&per_page=2', ['earlier, higher id', 'earlier, lower id']],
    ]);

    it('lists every order, 10 a page, when the parameters are empty', function () {
        $store = Store::factory()->sellable()->create();
        sellerOrder($store);
        sellerOrder($store, sellerOrderStates()['delivered']);

        listSellerOrders($store, '?status=&payment_status=&fulfillment_status=&q=%20&sort=&page=&per_page=')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 10);
    });

    it('returns 422 on the field of a wrong parameter', function (string $query, string $field) {
        listSellerOrders(Store::factory()->sellable()->create(), $query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'unknown status' => ['?status=paid', 'status'],
        'unknown payment status' => ['?payment_status=late_paid', 'payment_status'],
        'unknown delivery step' => ['?fulfillment_status=packed', 'fulfillment_status'],
        'unknown sort' => ['?sort=newest', 'sort'],
        'search over 100 characters' => ['?q='.str_repeat('a', 101), 'q'],
        'page zero' => ['?page=0', 'page'],
        'no rows a page' => ['?per_page=0', 'per_page'],
        'more than 50 rows a page' => ['?per_page=51', 'per_page'],
    ]);
});

describe('what the list says about all of the store\'s orders', function () {
    it('counts them by status and delivery step, whatever is filtered and without other stores', function () {
        $store = Store::factory()->sellable()->create();
        $states = sellerOrderStates();
        $toPrepare = sellerOrder($store, $states['to prepare']);
        $howMany = ['waiting' => 1, 'processing' => 2, 'shipped' => 3, 'delivered' => 4, 'expired' => 5, 'cancelled, refunded' => 6];

        foreach ($howMany as $state => $count) {
            Order::factory()->count($count)->for($store)->create($states[$state]);
        }

        sellerOrder(Store::factory()->sellable()->create(), [...$states['to prepare'], 'created_at' => now()->subYear()]);

        listSellerOrders($store, '?status=expired&q=nothing&sort=oldest&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.counts', ['all' => 22, 'pending_payment' => 1, 'confirmed' => 10, 'expired' => 5, 'cancelled' => 6])
            ->assertJsonPath('meta.confirmed_by_delivery', ['unfulfilled' => 1, 'processing' => 2, 'shipped' => 3, 'delivered' => 4])
            ->assertJsonPath('meta.next_to_prepare.number', $toPrepare->number);
    });

    it('names as next to prepare the oldest paid order not started, the lower id between equal times', function () {
        $store = Store::factory()->sellable()->create();
        $states = sellerOrderStates();

        foreach (['waiting', 'processing', 'expired, refunding', 'cancelled, refunding'] as $state) {
            sellerOrder($store, [...$states[$state], 'created_at' => '2026-03-01 10:00:00']);
        }

        sellerOrder($store, [...$states['to prepare'], 'created_at' => '2026-03-03 10:00:00']);
        $oldest = sellerOrder($store, [...$states['to prepare'], 'created_at' => '2026-03-02 10:00:00']);
        sellerOrder($store, [...$states['to prepare'], 'created_at' => '2026-03-02 10:00:00']);

        listSellerOrders($store)->assertOk()->assertJsonPath('meta.next_to_prepare.number', $oldest->number);
    });

    it('sends zero counts and nothing to prepare for a store without orders', function () {
        listSellerOrders(Store::factory()->sellable()->create())
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.counts', ['all' => 0, 'pending_payment' => 0, 'confirmed' => 0, 'expired' => 0, 'cancelled' => 0])
            ->assertJsonPath('meta.confirmed_by_delivery', ['unfulfilled' => 0, 'processing' => 0, 'shipped' => 0, 'delivered' => 0])
            ->assertJson(fn (AssertableJson $json) => $json->where('meta.next_to_prepare', null)->etc());
    });

    it('runs the same number of queries for one order and for four', function () {
        $queriesFor = function (int $orderCount): int {
            $store = Store::factory()->sellable()->create();

            foreach (range(1, $orderCount) as $ignored) {
                $item = sellerOrder($store, sellerOrderStates()['to prepare'])->items()->sole();
                ProductImage::factory()->for($item->variant->product)->create();
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            listSellerOrders($store)->assertOk()->assertJsonCount($orderCount, 'data');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        expect($queriesFor(4))->toBe($queriesFor(1));
    });
});

describe('seller order routes access', function () {
    it('returns 401 to a guest and 403 to a user without a store', function (string $method, string $path) {
        $this->json($method, $path)->assertUnauthorized();

        Sanctum::actingAs(User::factory()->create());
        $this->json($method, $path)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with([
        'list' => ['GET', '/api/vendor/orders'],
        'details' => ['GET', '/api/vendor/orders/CH-000001'],
        'delivery step' => ['POST', '/api/vendor/orders/CH-000001/fulfillment'],
        'cancel' => ['POST', '/api/vendor/orders/CH-000001/cancel'],
    ]);
});
