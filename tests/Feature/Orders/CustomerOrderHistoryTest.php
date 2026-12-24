<?php

use App\Domain\Catalog\Models\ProductImage;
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
 * `GET /api/orders` (US-ORD-04): the shopper's own orders across stores.
 */

function listOwnOrders(User $shopper, string $query = ''): TestResponse
{
    Sanctum::actingAs($shopper);

    return test()->getJson('/api/orders'.$query);
}

/**
 * An order of the shopper with one line, from a store and a product with these names.
 *
 * @param  array<string, mixed>  $attributes
 */
function historyOrder(User $shopper, string $storeName = 'Cedar', string $productName = 'Hoodie', array $attributes = []): Order
{
    $order = Order::factory()
        ->for($shopper)
        ->for(Store::factory()->sellable()->state(['name' => $storeName]))
        ->create($attributes);
    OrderItem::factory()->for($order)->create(['product_name' => $productName]);

    return $order;
}

/**
 * The attributes of an order in every state an order can be listed in.
 *
 * @return array<string, array<string, mixed>>
 */
function listedStates(): array
{
    $confirmed = ['status' => OrderStatus::Confirmed, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now()];
    $cancelled = ['status' => OrderStatus::Cancelled, 'paid_at' => now()];
    $expired = ['status' => OrderStatus::Expired];

    return [
        'waiting' => [],
        'confirmed' => $confirmed,
        'processing' => [...$confirmed, 'fulfillment_status' => FulfillmentStatus::Processing],
        'shipped' => [...$confirmed, 'fulfillment_status' => FulfillmentStatus::Shipped],
        'delivered' => [...$confirmed, 'fulfillment_status' => FulfillmentStatus::Delivered],
        'expired unpaid' => $expired,
        'expired and refunded' => [...$expired, 'payment_status' => PaymentStatus::Refunded, 'paid_at' => now(), 'refunded_at' => now()],
        'cancelled' => [...$cancelled, 'payment_status' => PaymentStatus::RefundPending],
        'cancelled and refunded' => [...$cancelled, 'payment_status' => PaymentStatus::Refunded, 'refunded_at' => now()],
        'cancelled, refund failed' => [...$cancelled, 'payment_status' => PaymentStatus::RefundFailed],
    ];
}

describe('US-ORD-04 order list', function () {
    it('sends a row with the order, its store, lines and payment page', function () {
        $this->freezeSecond();
        config(['commerce.image.disk' => 'public', 'filesystems.disks.public.url' => 'https://img.test']);
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create([
            'slug' => 'cedar', 'name' => 'Cedar', 'theme' => ['primary' => '#112233'], 'logo_object_key' => 'stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70',
        ]);
        $order = Order::factory()->for($shopper)->for($store)->create(['checkout_url' => 'https://checkout.stripe.test/cs_1']);
        $item = OrderItem::factory()->for($order)->create([
            'product_name' => 'Hoodie', 'variant_label' => 'M', 'sku' => 'HOOD-M', 'unit_price_cents' => 5000, 'quantity' => 2,
        ]);
        $photo = ProductImage::factory()->for($item->variant->product)->create(['alt_text' => null]);

        listOwnOrders($shopper)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJson(fn (AssertableJson $json) => $json->where('data.0', [
                'number' => $order->number,
                'created_at' => now()->toIso8601String(),
                'status' => 'pending_payment',
                'payment_status' => 'unpaid',
                'fulfillment_status' => 'unfulfilled',
                'store' => [
                    'id' => $store->id, 'slug' => 'cedar', 'name' => 'Cedar', 'theme' => ['primary' => '#112233'],
                    'logo' => ['urls' => [
                        '128' => 'https://img.test/stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70_128.webp',
                        '512' => 'https://img.test/stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70_512.webp',
                    ]],
                    'is_available' => true,
                ],
                'grand_total_cents' => 12900,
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
                    'image' => ['urls' => [
                        '400' => "https://img.test/{$photo->object_key}_400.webp",
                        '800' => "https://img.test/{$photo->object_key}_800.webp",
                        '1600' => "https://img.test/{$photo->object_key}_1600.webp",
                    ], 'alt_text' => null],
                ]],
                'reserved_until' => now()->addMinutes(31)->toIso8601String(),
                'checkout_url' => 'https://checkout.stripe.test/cs_1',
            ])->etc());
    });

    it('sends no payment page once the time to pay is over and says when the store is unavailable', function () {
        $order = Order::factory()
            ->for(Store::factory()->suspended())
            ->create(['checkout_url' => 'https://pay.test', 'reserved_until' => now()->subSecond()]);

        listOwnOrders($order->user)
            ->assertOk()
            ->assertJsonPath('data.0.checkout_url', null)
            ->assertJsonPath('data.0.store.is_available', false)
            ->assertJsonMissingPath('data.0.store.status');
    });

    it('lists only the shopper\'s own orders', function () {
        $shopper = User::factory()->create();
        $own = historyOrder($shopper);
        historyOrder(User::factory()->create());

        listOwnOrders($shopper)
            ->assertOk()
            ->assertJsonPath('data.*.number', [$own->number])
            ->assertJsonPath('meta.counts.all', 1)
            ->assertJsonPath('meta.orders_count', 1)
            ->assertJsonPath('meta.stores_count', 1);
    });

    it('returns 401 without a token', function () {
        $this->getJson('/api/orders')->assertUnauthorized();
    });

    it('runs the same number of queries for one order and for four', function () {
        $queriesFor = function (int $orderCount): int {
            $shopper = User::factory()->create();

            foreach (range(1, $orderCount) as $ignored) {
                $item = historyOrder($shopper)->items()->sole();
                ProductImage::factory()->for($item->variant->product)->create();
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            listOwnOrders($shopper)->assertOk()->assertJsonCount($orderCount, 'data');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        expect($queriesFor(4))->toBe($queriesFor(1));
    });
});

describe('order list groups', function () {
    it('lists in a group only its orders and counts every order in exactly one group', function (string $group, array $expected) {
        $shopper = User::factory()->create();
        $numbers = array_map(fn (array $attributes) => historyOrder($shopper, attributes: $attributes)->number, listedStates());

        $response = listOwnOrders($shopper, "?group={$group}");

        $response->assertOk()
            ->assertJsonPath('meta.total', count($expected))
            ->assertJsonPath('meta.counts', ['all' => 10, 'waiting' => 1, 'on_the_way' => 3, 'delivered' => 1, 'closed' => 5]);
        expect($response->json('data.*.number'))->toEqualCanonicalizing(array_map(fn (string $state) => $numbers[$state], $expected));
    })->with([
        'waiting' => ['waiting', ['waiting']],
        'on the way' => ['on_the_way', ['confirmed', 'processing', 'shipped']],
        'delivered' => ['delivered', ['delivered']],
        'closed' => ['closed', ['expired unpaid', 'expired and refunded', 'cancelled', 'cancelled and refunded', 'cancelled, refund failed']],
    ]);

    it('counts what matches the search whatever the group and page, and totals every order', function () {
        $shopper = User::factory()->create();
        $cedar = Store::factory()->sellable()->create(['name' => 'Cedar']);

        foreach (['expired unpaid', 'delivered', 'delivered'] as $state) {
            $order = Order::factory()->for($shopper)->for($cedar)->create(listedStates()[$state]);
            OrderItem::factory()->for($order)->create(['product_name' => 'Linen towel']);
        }

        historyOrder($shopper, 'Birch', 'Mug');

        listOwnOrders($shopper, '?q=towel&group=closed&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.counts', ['all' => 3, 'waiting' => 0, 'on_the_way' => 0, 'delivered' => 2, 'closed' => 1])
            ->assertJsonPath('meta.orders_count', 4)
            ->assertJsonPath('meta.stores_count', 2);
    });
});

describe('order list search', function () {
    it('finds orders by number, store or product name, ignoring case and taking wildcards literally', function (string $search, string $found) {
        $shopper = User::factory()->create();
        $orders = [
            'plain' => historyOrder($shopper, 'Cedar Home', 'Linen Towel'),
            'percent' => historyOrder($shopper, 'Nile 100% Cotton', 'Mug'),
            'underscore' => historyOrder($shopper, 'Birch', 'Desk_Lamp'),
            'backslash' => historyOrder($shopper, 'Palm', 'Black\\White Print'),
        ];
        $term = $search === 'number' ? strtolower($orders['plain']->number) : $search;

        listOwnOrders($shopper, '?q='.urlencode($term))
            ->assertOk()
            ->assertJsonPath('data.*.number', [$orders[$found]->number])
            ->assertJsonPath('meta.counts.all', 1);
    })->with([
        'order number' => ['number', 'plain'],
        'store name' => ['cedar h', 'plain'],
        'product name' => ['TOWEL', 'plain'],
        'percent sign' => ['%', 'percent'],
        'underscore' => ['_', 'underscore'],
        'backslash' => ['\\', 'backslash'],
    ]);
});

describe('order list order and pages', function () {
    it('lists the newest first, the higher id first among equal times, in pages', function (int $page, array $expected) {
        $shopper = User::factory()->create();
        $numbers = [
            'earlier, lower id' => historyOrder($shopper, attributes: ['created_at' => '2026-03-01 10:00:00'])->number,
            'newest' => historyOrder($shopper, attributes: ['created_at' => '2026-03-02 10:00:00'])->number,
            'earlier, higher id' => historyOrder($shopper, attributes: ['created_at' => '2026-03-01 10:00:00'])->number,
        ];

        listOwnOrders($shopper, "?per_page=2&page={$page}")
            ->assertOk()
            ->assertJsonPath('data.*.number', array_map(fn (string $name) => $numbers[$name], $expected))
            ->assertJsonPath('meta.total', 3);
    })->with([
        'first page' => [1, ['newest', 'earlier, higher id']],
        'last page' => [2, ['earlier, lower id']],
        'past the last page' => [3, []],
    ]);

    it('lists every order, 20 a page, when the parameters are empty', function () {
        $shopper = User::factory()->create();
        historyOrder($shopper);
        historyOrder($shopper, attributes: listedStates()['delivered']);

        listOwnOrders($shopper, '?group=&q=%20&page=&per_page=')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 20);
    });

    it('returns 422 on the field of a wrong parameter', function (string $query, string $field) {
        listOwnOrders(User::factory()->create(), $query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'unknown group' => ['?group=late_paid', 'group'],
        'search over 100 characters' => ['?q='.str_repeat('a', 101), 'q'],
        'page zero' => ['?page=0', 'page'],
        'page that is not a number' => ['?page=two', 'page'],
        'no rows a page' => ['?per_page=0', 'per_page'],
        'more than 50 rows a page' => ['?per_page=51', 'per_page'],
    ]);
});
