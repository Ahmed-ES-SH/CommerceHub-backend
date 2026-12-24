<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/admin/orders` (US-ORD-02): the orders of every store.
 */

function listAdminOrders(string $query = '', ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson('/api/admin/orders'.$query);
}

/**
 * An order with one line. The customer's name is set, so a generated one can't match a search by
 * chance.
 *
 * @param  array<string, mixed>  $attributes
 */
function adminListedOrder(?Store $store = null, ?User $customer = null, array $attributes = []): Order
{
    $order = Order::factory()
        ->for($customer ?? User::factory()->create(['name' => 'Nour Adel']))
        ->for($store ?? Store::factory()->sellable()->create(['name' => 'Moss']))
        ->create($attributes);
    OrderItem::factory()->for($order)->create();

    return $order;
}

/**
 * Orders of two stores, in the states the filters tell apart.
 *
 * @return array<string, string> order numbers by name
 */
function filterableAdminOrders(): array
{
    $cedar = Store::factory()->sellable()->create(['slug' => 'cedar', 'name' => 'Cedar']);
    $birch = Store::factory()->sellable()->create(['slug' => 'birch', 'name' => 'Birch']);
    $paid = ['status' => OrderStatus::Confirmed, 'payment_status' => PaymentStatus::Paid, 'paid_at' => now()];
    $refunded = ['status' => OrderStatus::Cancelled, 'payment_status' => PaymentStatus::Refunded, 'paid_at' => now(), 'refunded_at' => now()];

    return [
        'cedar waiting' => adminListedOrder($cedar)->number,
        'cedar paid' => adminListedOrder($cedar, attributes: $paid)->number,
        'birch shipped' => adminListedOrder($birch, attributes: [...$paid, 'fulfillment_status' => FulfillmentStatus::Shipped])->number,
        'birch refunded' => adminListedOrder($birch, attributes: $refunded)->number,
    ];
}

function approveStore(Store $store): void
{
    StoreStatusChange::factory()->for($store)->create(['from_status' => StoreStatus::Pending, 'to_status' => StoreStatus::Active]);
}

describe('US-ORD-02 a row of the admin order list', function () {
    it('carries what the list shows, and no email or Stripe id', function () {
        $this->freezeSecond();
        config(['commerce.image.disk' => 'public', 'filesystems.disks.public.url' => 'https://img.test']);
        $store = Store::factory()->suspended()->create(['slug' => 'cedar', 'name' => 'Cedar Home', 'theme' => ['primary_color' => '#112233']]);
        $customer = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);
        $order = Order::factory()->paid()->for($customer)->for($store)->create([
            'stripe_checkout_session_id' => 'cs_test_secret',
            'stripe_payment_intent_id' => 'pi_test_secret',
        ]);
        $first = OrderItem::factory()->for($order)->create(['product_name' => 'Hoodie', 'quantity' => 2]);
        OrderItem::factory()->for($order)->create(['product_name' => 'Mug', 'quantity' => 3]);
        $photo = ProductImage::factory()->for($first->variant->product)->create(['alt_text' => 'Front']);

        $response = listAdminOrders()->assertOk()->assertJsonCount(1, 'data');

        expect($response->json('data.0'))->toEqual([
            'number' => $order->number,
            'created_at' => now()->toIso8601String(),
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'fulfillment_status' => 'unfulfilled',
            'paid_at' => now()->toIso8601String(),
            'store' => [
                'id' => $store->id,
                'slug' => 'cedar',
                'name' => 'Cedar Home',
                'theme' => ['primary_color' => '#112233'],
                'logo' => null,
                'initials' => 'CH',
            ],
            'customer_name' => 'Omar Khaled',
            'grand_total_cents' => 12900,
            'item_count' => 5,
            'first_item' => [
                'product_name' => 'Hoodie',
                'image' => ['urls' => [
                    '400' => "https://img.test/{$photo->object_key}_400.webp",
                    '800' => "https://img.test/{$photo->object_key}_800.webp",
                    '1600' => "https://img.test/{$photo->object_key}_1600.webp",
                ], 'alt_text' => 'Front'],
            ],
        ])->and($response->getContent())
            ->not->toContain('omar@example.com')
            ->not->toContain('cs_test_secret')
            ->not->toContain('pi_test_secret');
    });
});

describe('admin order list filters', function () {
    it('lists only the orders that meet every filter and the search', function (string $query, array $expected) {
        $numbers = filterableAdminOrders();

        $response = listAdminOrders($query)->assertOk()->assertJsonPath('meta.total', count($expected));

        expect($response->json('data.*.number'))
            ->toEqualCanonicalizing(array_map(fn (string $name) => $numbers[$name], $expected));
    })->with([
        'status' => ['?status=confirmed', ['cedar paid', 'birch shipped']],
        'payment status' => ['?payment_status=refunded', ['birch refunded']],
        'delivery step' => ['?fulfillment_status=shipped', ['birch shipped']],
        'store' => ['?store=cedar', ['cedar waiting', 'cedar paid']],
        'a web address no store has' => ['?store=0', []],
        'every filter and a search' => ['?store=birch&status=confirmed&payment_status=paid&fulfillment_status=shipped&q=birch', ['birch shipped']],
        'filters that no order meets together' => ['?store=cedar&payment_status=refunded', []],
        'a search that matches only orders the filter leaves out' => ['?status=pending_payment&q=birch', []],
    ]);

    it('lists every order, 20 a page, when the parameters are empty', function () {
        filterableAdminOrders();

        listAdminOrders('?store=&status=&payment_status=&fulfillment_status=&q=%20&sort=&page=&per_page=')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('meta.per_page', 20);
    });

    it('returns 422 for a parameter it cannot use', function (string $query, string $field) {
        listAdminOrders($query)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'unknown status' => ['?status=paid', 'status'],
        'unknown payment status' => ['?payment_status=late', 'payment_status'],
        'unknown delivery step' => ['?fulfillment_status=sent', 'fulfillment_status'],
        'unknown sort' => ['?sort=newest', 'sort'],
        'web address over 100 characters' => ['?store='.str_repeat('a', 101), 'store'],
        'search over 100 characters' => ['?q='.str_repeat('a', 101), 'q'],
        'search as a list' => ['?q[]=a', 'q'],
        'page 0' => ['?page=0', 'page'],
        'page size 0' => ['?per_page=0', 'per_page'],
        'page size over 50' => ['?per_page=51', 'per_page'],
    ]);
});

describe('admin order list search', function () {
    it('finds an order by part of its number, customer name or store name, ignoring case', function (string $term) {
        $wanted = adminListedOrder(
            Store::factory()->sellable()->create(['name' => 'Copper Kettle']),
            User::factory()->create(['name' => 'Omar Khaled']),
        );
        adminListedOrder();
        $term = $term === 'number' ? strtolower($wanted->number) : $term;

        listAdminOrders('?q='.urlencode($term))->assertOk()->assertJsonPath('data.*.number', [$wanted->number]);
    })->with([
        'number' => 'number',
        'customer name' => 'kHAL',
        'store name' => 'per ket',
    ]);

    it('takes the characters LIKE treats as wildcards as plain text', function (string $character) {
        $wanted = adminListedOrder(Store::factory()->sellable()->create(['name' => "Has {$character} mark"]));
        adminListedOrder();

        listAdminOrders('?q='.urlencode($character))->assertOk()->assertJsonPath('data.*.number', [$wanted->number]);
    })->with(['percent' => '%', 'underscore' => '_', 'backslash' => '\\']);
});

describe('admin order list order and pages', function () {
    it('lists the newest first unless a sort is sent', function (string $query, array $expected) {
        $numbers = collect([
            'first' => ['2026-03-01 10:00:00', 9000],
            'second' => ['2026-03-02 10:00:00', 1000],
            'third' => ['2026-03-03 10:00:00', 5000],
        ])->map(fn (array $row) => adminListedOrder(attributes: [
            'created_at' => $row[0], 'subtotal_cents' => $row[1], 'shipping_cents' => 0, 'tax_cents' => 0, 'grand_total_cents' => $row[1],
        ])->number);

        listAdminOrders($query)
            ->assertOk()
            ->assertJsonPath('data.*.number', array_map(fn (string $name) => $numbers[$name], $expected));
    })->with([
        'no sort' => ['', ['third', 'second', 'first']],
        'highest total' => ['?sort=highest', ['first', 'third', 'second']],
    ]);

    it('answers the page asked for, with the number of all that match', function () {
        adminListedOrder(attributes: ['created_at' => '2026-03-02 10:00:00']);
        $older = adminListedOrder(attributes: ['created_at' => '2026-03-01 10:00:00']);
        $admin = User::factory()->platformAdmin()->create();

        listAdminOrders('?per_page=1&page=2', $admin)
            ->assertOk()
            ->assertJsonPath('data.*.number', [$older->number])
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.last_page', 2);
        listAdminOrders('?per_page=1&page=3', $admin)->assertOk()->assertJsonCount(0, 'data');
    });
});

describe('what the admin order list says about all orders', function () {
    beforeEach(function () {
        Queue::fake([RefundOrder::class]);
    });

    it('is empty without orders', function () {
        $response = listAdminOrders()->assertOk()->assertJsonCount(0, 'data');

        expect($response->json('meta'))->toMatchArray([
            'all_count' => 0,
            'filter_stores' => [],
            'oldest_failed_refund' => null,
            'open_refund_failed_count' => 0,
        ]);
    });

    it('offers every store that was ever approved, from A to Z, for the store filter', function () {
        $suspendedSince = Store::factory()->suspended()->create(['slug' => 'cedar', 'name' => 'Cedar']);
        approveStore($suspendedSince);
        approveStore($suspendedSince);
        approveStore(Store::factory()->active()->create(['slug' => 'apple', 'name' => 'Apple']));
        StoreStatusChange::factory()
            ->for(Store::factory()->rejected()->create(['name' => 'Birch']))
            ->create(['from_status' => StoreStatus::Pending, 'to_status' => StoreStatus::Rejected]);
        Store::factory()->pending()->create(['name' => 'Dune']);

        listAdminOrders()
            ->assertOk()
            ->assertJsonPath('meta.filter_stores', [['slug' => 'apple', 'name' => 'Apple'], ['slug' => 'cedar', 'name' => 'Cedar']]);
    });

    it('counts all orders and open refund alerts and shows the oldest, whatever is listed', function () {
        $this->freezeSecond();
        $store = Store::factory()->sellable()->create(['slug' => 'cedar', 'name' => 'Cedar']);
        $customer = User::factory()->create(['name' => 'Omar Khaled']);
        $order = reservedOrder(['user_id' => $customer->id, 'store_id' => $store->id]);
        // A wrong amount: what has to go back is what was paid, not the total. It also raises an alert of another type.
        deliverPaidSession($order, sessionChanges: ['amount_total' => 100]);
        $refundAlert = fn (Order $about, array $attributes) => AdminAlert::factory()
            ->create(['type' => AdminAlertType::RefundFailed, 'order_id' => $about->id, ...$attributes]);
        $refundAlert(adminListedOrder(), ['created_at' => now()->subDay()]);
        $refundAlert($order, ['created_at' => now()->subDays(2)]);
        $refundAlert(adminListedOrder(), ['created_at' => now()->subDays(3), 'resolved_at' => now()]);
        AdminAlert::factory()->create(['created_at' => now()->subDays(5)]);

        $response = listAdminOrders('?status=expired&store=nowhere&q=nothing&sort=lowest&page=2&per_page=1')
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.all_count', 3)
            ->assertJsonPath('meta.open_refund_failed_count', 2);

        expect($response->json('meta.oldest_failed_refund'))->toEqual([
            'order_number' => $order->number,
            'payment_status' => 'refund_pending',
            'customer_name' => 'Omar Khaled',
            'amount_cents' => 100,
            'alerted_at' => now()->subDays(2)->toIso8601String(),
            'store' => ['id' => $store->id, 'slug' => 'cedar', 'name' => 'Cedar', 'theme' => [], 'logo' => null, 'initials' => 'C'],
            'first_item' => ['product_name' => $order->items()->sole()->product_name, 'image' => null],
        ]);
    });
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads the order list', function () {
    it('sees real customers hidden and cannot search for them', function (string $term, array $names) {
        adminListedOrder(Store::factory()->sellable()->create(['name' => 'Cedar']), User::factory()->create(['name' => 'Omar Khaled']));
        adminListedOrder(customer: User::factory()->demo()->create(['name' => 'Salma Nabil']));

        listAdminOrders('?q='.urlencode($term), User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('data.*.customer_name', $names)
            ->assertJsonPath('meta.total', count($names));
    })->with([
        'a real name' => ['Khaled', []],
        'a sample name' => ['Nabil', ['Salma Nabil']],
        'the store of a real customer' => ['Cedar', ['O••• K•••']],
    ]);

    it('sees the customer of the oldest failed refund hidden', function () {
        $order = adminListedOrder(customer: User::factory()->create(['name' => 'Omar Khaled']));
        AdminAlert::factory()->create(['type' => AdminAlertType::RefundFailed, 'order_id' => $order->id]);

        listAdminOrders('', User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('meta.oldest_failed_refund.customer_name', 'O••• K•••');
    });
});

describe('admin order list queries', function () {
    it('runs as many queries for four orders with alerts as for one', function () {
        $admin = User::factory()->platformAdmin()->create();
        $addOrder = function (): void {
            $order = adminListedOrder();
            ProductImage::factory()->for($order->items()->sole()->variant->product)->create();
            AdminAlert::factory()->create(['type' => AdminAlertType::RefundFailed, 'order_id' => $order->id]);
            approveStore($order->store);
        };
        $countQueries = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            listAdminOrders('?q=moss', $admin)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $addOrder();
        $forOne = $countQueries();

        $addOrder();
        $addOrder();
        $addOrder();

        expect($countQueries())->toBe($forOne);
    });
});

describe('the admin order list is for platform admins', function () {
    it('returns 401 to a guest', function () {
        $this->getJson('/api/admin/orders')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to a signed-in user who is not an admin', function (User $user) {
        listAdminOrders('', $user)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with([
        'a customer' => fn () => User::factory()->create(),
        'a seller' => fn () => Store::factory()->active()->create()->owner,
    ]);
});
