<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * `GET /api/vendor/coupons` (US-CPN-01, contracts/vendor.md §Coupon list): the store's coupons, their
 * statuses, filters and sorts, and what the answer says about all of them.
 */

/**
 * @return list<string> the codes of the listed coupons, in order
 */
function listedCouponCodes(string $query): array
{
    return test()->getJson('/api/vendor/coupons'.$query)->assertOk()->json('data.*.code');
}

/**
 * An active product of the store with one variant at the price.
 */
function productOnSale(Store $store, int $priceCents): ProductVariant
{
    return ProductVariant::factory()->for(Product::factory()->for($store)->active())->create(['price_cents' => $priceCents]);
}

describe('US10 the status of a coupon', function () {
    it('is the same in the answer, the filter, the counts and at checkout', function (array $terms, string $status, ?string $refusal) {
        $this->travelTo(CarbonImmutable::parse('2026-12-27 14:30:00.900'));
        [$shopper, $store] = shopperAtCheckout();
        $coupon = Coupon::factory()->for($store)->create(['code' => 'SUBJECT', ...$terms]);
        $counts = ['active' => 0, 'scheduled' => 0, 'limit_reached' => 0, 'expired' => 0, 'off' => 0, $status => 1];

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=SUBJECT")
            ->assertOk()
            ->assertJsonPath('data.coupon.reason', $refusal);
        actingAsSellerOf($store);

        $this->getJson("/api/vendor/coupons?status={$status}")
            ->assertOk()
            ->assertJsonPath('data.0.id', $coupon->id)
            ->assertJsonPath('data.0.status', $status)
            ->assertJsonPath('meta.counts', $counts)
            ->assertJsonPath('meta.newest_active.id', $status === 'active' ? $coupon->id : null);
    })->with([
        'switched off, whatever else' => [
            ['is_active' => false, 'expires_at' => '2026-01-01 00:00:00', 'usage_limit' => 1, 'used_count' => 1], 'off', 'not_valid',
        ],
        'a second past its end, even at its limit' => [
            ['expires_at' => '2026-12-27 14:29:59', 'usage_limit' => 1, 'used_count' => 1], 'expired', 'expired',
        ],
        'at its limit, even before its start' => [
            ['starts_at' => '2027-01-01 00:00:00', 'usage_limit' => 2, 'used_count' => 2], 'limit_reached', 'not_valid',
        ],
        'at its limit' => [['usage_limit' => 2, 'used_count' => 2], 'limit_reached', 'limit'],
        'a second before its start' => [['starts_at' => '2026-12-27 14:30:01'], 'scheduled', 'not_valid'],
        'in its first second' => [['starts_at' => '2026-12-27 14:30:00'], 'active', null],
        'in its last second' => [['expires_at' => '2026-12-27 14:30:00'], 'active', null],
        'with a use left' => [['usage_limit' => 2, 'used_count' => 1], 'active', null],
    ]);
});

describe('US10 the coupon list', function () {
    it('lists only the store\'s coupons, ten a page, with facts that no parameter changes', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-27 14:30:00'));
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $active = Coupon::factory()->for($store)->create();
        Coupon::factory()->for($store)->count(10)->create(['is_active' => false]);
        orderWithCoupon(Coupon::factory()->create());

        $all = $this->getJson('/api/vendor/coupons')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('meta.per_page', 10)
            ->assertJsonPath('meta.total', 11)
            ->assertJsonPath('meta.total_all', 11)
            ->assertJsonPath('meta.counts', ['active' => 1, 'scheduled' => 0, 'limit_reached' => 0, 'expired' => 0, 'off' => 10])
            ->assertJsonPath('meta.now', '2026-12-27T14:30:00+00:00')
            ->assertJsonPath('meta.newest_active.id', $active->id)
            ->assertJsonPath('meta.last_use', null);
        $filtered = $this->getJson('/api/vendor/coupons?status=off&q=NOTHING&sort=used&page=3&per_page=1')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);

        foreach (['counts', 'total_all', 'newest_active', 'last_use', 'preview'] as $fact) {
            expect($filtered->json("meta.{$fact}"))->toBe($all->json("meta.{$fact}"));
        }
    });

    it('says nothing about coupons in a store without one', function () {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $this->getJson('/api/vendor/coupons')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total_all', 0)
            ->assertJsonPath('meta.newest_active', null)
            ->assertJsonPath('meta.last_use', null)
            ->assertJsonPath('meta.preview', null);
    });

    it('sorts with coupons without an end last, and the newest first among equals', function (string $query, array $codes) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());

        foreach ([
            ['A', '2026-12-01', 2, '2027-01-01'],
            ['B', '2026-12-03', 0, null],
            ['C', '2026-12-02', 2, '2027-02-01'],
            ['D', '2026-12-02', 1, null],
        ] as [$code, $createdAt, $uses, $expiresAt]) {
            Coupon::factory()->for($store)->create([
                'code' => "CODE-{$code}", 'created_at' => $createdAt, 'used_count' => $uses, 'expires_at' => $expiresAt,
            ]);
        }

        expect(listedCouponCodes($query))->toBe(array_map(fn (string $code): string => "CODE-{$code}", $codes));
    })->with([
        'no sort: newest, then the later of two' => ['', ['B', 'D', 'C', 'A']],
        'fewest used' => ['?sort=used', ['B', 'D', 'C', 'A']],
        'most used' => ['?sort=used-desc', ['C', 'A', 'D', 'B']],
        'ends first' => ['?sort=ends', ['A', 'C', 'B', 'D']],
        'ends last' => ['?sort=ends-desc', ['C', 'A', 'B', 'D']],
        'empty parameters' => ['?status=&q=&sort=&page=&per_page=', ['B', 'D', 'C', 'A']],
    ]);

    it('searches any part of the code, taking the search as written, together with the status', function (string $query, array $codes) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        Coupon::factory()->for($store)->create(['code' => 'SAVE_10', 'created_at' => '2026-12-02']);
        Coupon::factory()->for($store)->create(['code' => 'SAVEX10', 'created_at' => '2026-12-01', 'is_active' => false]);

        expect(listedCouponCodes($query))->toBe($codes);
    })->with([
        'part of it, in any case' => ['?q=ave', ['SAVE_10', 'SAVEX10']],
        'an underscore' => ['?q=e_1', ['SAVE_10']],
        'a percent sign' => ['?q=S%250', []],
        'a backslash' => ['?q=SAVE%5C', []],
        'with a status' => ['?q=ave&status=off', ['SAVEX10']],
    ]);

    it('refuses a parameter outside its rules', function (string $query, string $field) {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $this->getJson('/api/vendor/coupons?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'an unknown status' => ['status=used', 'status'],
        'a search too long' => ['q='.str_repeat('A', 101), 'q'],
        'an unknown sort' => ['sort=code', 'sort'],
        'page zero' => ['page=0', 'page'],
        'too many a page' => ['per_page=101', 'per_page'],
    ]);
});

describe('US10 the last use and the checkout preview', function () {
    it('shows the newest order with a coupon that did not expire, as it was paid', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create(['used_count' => 2]);
        orderWithCoupon($coupon, ['created_at' => '2026-12-01 10:00:00']);
        $newest = orderWithCoupon($coupon, [
            'created_at' => '2026-12-02 10:00:00',
            'user_id' => User::factory()->create(['name' => 'Mona Hassan']),
            'subtotal_cents' => 32200, 'discount_cents' => 3220, 'shipping_cents' => 1500,
            'tax_cents' => 4057, 'grand_total_cents' => 34537,
        ]);
        $item = OrderItem::factory()->for($newest)->create(['product_name' => 'Ramen bowl']);
        Order::factory()->expired()->for($store)->create([
            'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'created_at' => '2026-12-03 10:00:00',
        ]);
        Order::factory()->paid()->for($store)->create(['created_at' => '2026-12-04 10:00:00']);

        $this->getJson('/api/vendor/coupons')
            ->assertOk()
            ->assertJsonPath('meta.last_use.coupon.id', $coupon->id)
            ->assertJsonPath('meta.last_use.order_number', $newest->number)
            ->assertJsonPath('meta.last_use.placed_at', '2026-12-02T10:00:00+00:00')
            ->assertJsonPath('meta.last_use.customer_name', 'Mona Hassan')
            ->assertJsonPath('meta.last_use.discount_cents', 3220)
            ->assertJsonCount(1, 'meta.last_use.items')
            ->assertJsonPath('meta.last_use.items.0.variant_id', $item->variant_id)
            ->assertJsonPath('meta.last_use.items.0.product_name', 'Ramen bowl')
            ->assertJsonPath('meta.preview.coupon.id', $coupon->id)
            ->assertJsonPath('meta.preview.kind', 'order')
            ->assertJsonPath('meta.preview.totals', [
                'subtotal_cents' => 32200, 'discount_cents' => 3220, 'shipping_cents' => 1500,
                'tax_cents' => 4057, 'grand_total_cents' => 34537,
            ])
            ->assertJsonMissingPath('meta.preview.min_subtotal_cents');
    });

    it('hides a real customer\'s name from the demo seller', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->for(User::factory()->demo(DemoRole::Vendor), 'owner')->create());
        orderWithCoupon(Coupon::factory()->for($store)->create(), ['user_id' => User::factory()->create(['name' => 'Mona Hassan'])]);

        $this->getJson('/api/vendor/coupons')->assertOk()->assertJsonPath('meta.last_use.customer_name', 'M••• H•••');
    });

    it('previews the newest active coupon on the store\'s products before the first use', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        productOnSale($store, priceCents: 14000);
        $active = Coupon::factory()->for($store)->percentage(1000)->create(['created_at' => '2026-12-01']);
        Coupon::factory()->for($store)->create(['created_at' => '2026-12-02', 'is_active' => false]);

        $this->getJson('/api/vendor/coupons')
            ->assertOk()
            ->assertJsonPath('meta.preview.coupon.id', $active->id)
            ->assertJsonPath('meta.preview.kind', 'example')
            ->assertJsonPath('meta.preview.totals', [
                'subtotal_cents' => 14000, 'discount_cents' => 1400, 'shipping_cents' => 1500,
                'tax_cents' => 1764, 'grand_total_cents' => 15864,
            ]);
    });

    it('previews the newest coupon when none is active, and says why there is no cart', function (?int $priceCents, array $preview) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());

        if ($priceCents !== null) {
            productOnSale($store, $priceCents);
        }

        Coupon::factory()->for($store)->create(['created_at' => '2026-12-01', 'is_active' => false]);
        $newest = Coupon::factory()->for($store)->create([
            'created_at' => '2026-12-02', 'is_active' => false, 'min_subtotal_cents' => 50000,
        ]);

        $sent = $this->getJson('/api/vendor/coupons')->assertOk()->json('meta.preview');

        expect($sent['coupon']['id'])->toBe($newest->id)
            ->and(array_diff_key($sent, ['coupon' => true]))->toBe($preview);
    })->with([
        'no active product' => [null, ['kind' => 'no_products']],
        'ten pieces are not enough' => [4999, ['kind' => 'below_minimum', 'min_subtotal_cents' => 50000]],
    ]);

    it('runs the same number of queries for one coupon and order as for many', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $addUsedCoupon = function () use ($store): void {
            $order = orderWithCoupon(Coupon::factory()->for($store)->create(['used_count' => 1]));
            OrderItem::factory()->for($order)->count(2)->create();
        };
        $queries = 0;
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $queries++;
        });
        $countQueries = function () use (&$queries, $store): int {
            Sanctum::actingAs($store->owner->fresh());
            $queries = 0;
            $this->getJson('/api/vendor/coupons')->assertOk();

            return $queries;
        };

        $addUsedCoupon();
        $forOne = $countQueries();
        foreach (range(1, 5) as $ignored) {
            $addUsedCoupon();
        }

        expect($countQueries())->toBe($forOne);
    });
});
