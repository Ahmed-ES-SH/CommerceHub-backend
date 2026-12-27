<?php

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

/*
 * A refused code (contracts/customer.md §Coupons at checkout): the quote answers with the reason and
 * the totals without a discount, and paying answers 422 and saves nothing. Only StripeGateway is
 * mocked. The shopper's cart is 28000 cents.
 */

dataset('refused codes', [
    'no such code' => [fn (User $shopper, Store $store): string => 'NO-SUCH-CODE', 'not_valid', 'COUPON_INVALID', []],
    'a badly written code' => [fn (User $shopper, Store $store): string => 'NO SPACES!', 'not_valid', 'COUPON_INVALID', []],
    'another store\'s code' => [fn (User $shopper, Store $store): string => Coupon::factory()->create()->code, 'not_valid', 'COUPON_INVALID', []],
    'turned off, even when also expired' => [
        fn (User $shopper, Store $store): string => Coupon::factory()->for($store)->create(['is_active' => false, 'expires_at' => now()->subDay()])->code,
        'not_valid', 'COUPON_INVALID', [],
    ],
    'not started' => [
        fn (User $shopper, Store $store): string => Coupon::factory()->for($store)->create(['starts_at' => now()->addMinute()])->code,
        'not_valid', 'COUPON_INVALID', [],
    ],
    'expired, even when also used, at its limit and below the minimum' => [
        fn (User $shopper, Store $store): string => couponHeldByAPaidOrder($store, $shopper, [
            'expires_at' => now()->subMinute(), 'usage_limit' => 1, 'min_subtotal_cents' => 50000,
        ])->code,
        'expired', 'COUPON_INVALID', [],
    ],
    'used, even when also at its limit and below the minimum' => [
        fn (User $shopper, Store $store): string => couponHeldByAPaidOrder($store, $shopper, ['usage_limit' => 1, 'min_subtotal_cents' => 50000])->code,
        'used', 'COUPON_ALREADY_USED', [],
    ],
    'at its limit, even when also below the minimum' => [
        fn (User $shopper, Store $store): string => Coupon::factory()->for($store)->create(['usage_limit' => 1, 'used_count' => 1, 'min_subtotal_cents' => 50000])->code,
        'limit', 'COUPON_INVALID', [],
    ],
    'a cart one cent below the minimum' => [
        fn (User $shopper, Store $store): string => Coupon::factory()->for($store)->create(['min_subtotal_cents' => 28001])->code,
        'minimum', 'COUPON_INVALID', ['min_subtotal_cents' => 28001],
    ],
]);

describe('US10 AC3 refused codes', function () {
    it('quotes the totals without a discount and gives the reason', function (Closure $makeCode, string $reason) {
        [$shopper, $store] = shopperAtCheckout();
        $code = $makeCode($shopper, $store);

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=".rawurlencode($code))
            ->assertOk()
            ->assertJsonPath('data.coupon.applied', false)
            ->assertJsonPath('data.coupon.reason', $reason)
            ->assertJsonPath('data.totals.discount_cents', 0)
            ->assertJsonPath('data.totals.grand_total_cents', 33420);
    })->with('refused codes');

    it('returns 422 to paying with it and makes no order', function (Closure $makeCode, string $reason, string $errorCode, array $moreDetails) {
        [$shopper, $store, $stripe] = shopperAtCheckout();
        $code = $makeCode($shopper, $store);
        $orderCount = Order::query()->count();

        checkOutWithCode($store, $code)
            ->assertUnprocessable()
            ->assertJsonPath('code', $errorCode)
            ->assertJsonPath('details', ['reason' => $reason, ...$moreDetails]);

        expect(Order::query()->count())->toBe($orderCount)
            ->and($stripe->requests)->toBe([]);
    })->with('refused codes');

    it('tells nothing but the reason about a code that is not valid', function () {
        [, $store] = shopperAtCheckout();
        Coupon::factory()->for($store)->create(['code' => 'SOON', 'starts_at' => now()->addDay()]);

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=soon")
            ->assertOk()
            ->assertJsonPath('data.coupon', ['code' => 'SOON', 'applied' => false, 'reason' => 'not_valid']);
    });

    it('sends the coupon\'s rules with any other reason', function () {
        [, $store] = shopperAtCheckout();
        Coupon::factory()->for($store)->fixed(2500)->create(['code' => 'BIGCART', 'min_subtotal_cents' => 50000]);

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=BIGCART")
            ->assertOk()
            ->assertJsonPath('data.coupon', [
                'code' => 'BIGCART',
                'applied' => false,
                'reason' => 'minimum',
                'type' => 'fixed',
                'percent_bps' => null,
                'amount_cents' => 2500,
                'min_subtotal_cents' => 50000,
                'below_free_shipping_notice' => false,
            ]);
    });

    it('applies a coupon whose minimum the subtotal just reaches', function () {
        [, $store] = shopperAtCheckout();
        Coupon::factory()->for($store)->create(['code' => 'JUSTENOUGH', 'min_subtotal_cents' => 28000]);

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=JUSTENOUGH")->assertOk()->assertJsonPath('data.coupon.applied', true);
    });

    it('answers a code with broken bytes as not valid', function () {
        [, $store] = shopperAtCheckout();

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=%FF%FE")
            ->assertOk()
            ->assertJsonPath('data.coupon', ['code' => '??', 'applied' => false, 'reason' => 'not_valid']);
    });

    it('takes both ends of the window, to the whole second', function (string $now, int $status, ?string $reason) {
        $this->travelTo(CarbonImmutable::parse($now));
        [, $store] = shopperAtCheckout();
        Coupon::factory()->for($store)->create(['code' => 'DECEMBER', 'starts_at' => '2026-12-01 00:00:00', 'expires_at' => '2026-12-31 23:59:59']);

        checkOutWithCode($store, 'DECEMBER')->assertStatus($status)->assertJsonPath('details.reason', $reason);
    })->with([
        'just before the start' => ['2026-11-30 23:59:59.999999', 422, 'not_valid'],
        'the first second' => ['2026-12-01 00:00:00', 201, null],
        'late in the last second' => ['2026-12-31 23:59:59.999999', 201, null],
        'the second after the end' => ['2027-01-01 00:00:00', 422, 'expired'],
    ]);

    it('leaves the pending order and its payment page as they are', function () {
        [, $store, $stripe] = shopperAtCheckout();
        $coupon = Coupon::factory()->for($store)->create(['code' => 'KILN10']);
        checkOutWithCode($store, 'KILN10')->assertCreated();
        $pending = Order::query()->sole()->getAttributes();
        $coupon->update(['is_active' => false]);

        checkOutWithCode($store, 'KILN10')->assertUnprocessable()->assertJsonPath('details.reason', 'not_valid');

        expect(Order::query()->sole()->getAttributes())->toBe($pending)
            ->and($stripe->requests)->toHaveCount(1);
        expectCouponUses($coupon, 1);
    });
});

describe('US10 AC4 a coupon that changes while the order is made', function () {
    it('returns 422 with the reason and saves nothing', function (array $change, string $reason) {
        [, $store, $stripe] = shopperAtCheckout();
        $coupon = Coupon::factory()->for($store)->create(['code' => 'KILN10', 'usage_limit' => 1]);
        // Between the check of the code and the taking of the use.
        Order::created(fn () => DB::table('coupons')->where('id', $coupon->id)->update($change));

        checkOutWithCode($store, 'KILN10')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'COUPON_INVALID')
            ->assertJsonPath('details', ['reason' => $reason]);

        $this->assertDatabaseEmpty('orders');
        $this->assertDatabaseEmpty('inventory_movements');
        expect(ProductVariant::query()->sole()->reserved)->toBe(0)
            ->and($stripe->requests)->toBe([]);
    })->with([
        'turned off' => [['is_active' => false], 'not_valid'],
        'expired' => [['expires_at' => '2020-01-01 00:00:00'], 'expired'],
        'the last use taken' => [['used_count' => 1], 'limit'],
    ]);

    it('returns 429 to try again when the coupon can be used again by the time it is read', function () {
        [, $store, $stripe] = shopperAtCheckout();
        $coupon = Coupon::factory()->for($store)->create(['code' => 'KILN10']);
        $switch = fn (bool $isActive) => DB::table('coupons')->where('id', $coupon->id)->update(['is_active' => $isActive]);
        Order::created(fn () => $switch(false));
        DB::listen(function (QueryExecuted $query) use ($switch): void {
            // Switched on again right after the use was refused.
            if (str_contains($query->sql, '"used_count" + 1')) {
                $switch(true);
            }
        });

        checkOutWithCode($store, 'KILN10')
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '5')
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        $this->assertDatabaseEmpty('orders');
        expect($stripe->requests)->toBe([]);
    });

    it('answers what happened just before the order was saved', function (Closure $happen, int $status, ?string $errorCode, ?array $details) {
        [$shopper, $store] = shopperAtCheckout();
        $coupon = Coupon::factory()->for($store)->create(['code' => 'KILN10']);
        Order::creating(fn (Order $order) => $happen($order, $shopper, $store, $coupon));

        checkOutWithCode($store, 'KILN10')
            ->assertStatus($status)
            ->assertJsonPath('code', $errorCode)
            ->assertJsonPath('details', $details);
    })->with([
        'the shopper used the coupon in another order' => [
            fn (Order $order, User $shopper, Store $store, Coupon $coupon) => Order::factory()->for($shopper)->for($store)->paid()
                ->createQuietly(['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]),
            422, 'COUPON_ALREADY_USED', ['reason' => 'used'],
        ],
        'the coupon was deleted' => [
            fn (Order $order, User $shopper, Store $store, Coupon $coupon) => $coupon->delete(),
            422, 'COUPON_INVALID', ['reason' => 'not_valid'],
        ],
        'the shopper got another pending order of this store' => [
            fn (Order $order, User $shopper, Store $store) => Order::factory()->for($shopper)->for($store)->createQuietly(),
            429, 'TOO_MANY_REQUESTS', null,
        ],
        // Nothing expected: it must not pass for one of the answers above.
        'another order took the same number' => [
            fn (Order $order) => $order->number = Order::factory()->createQuietly()->refresh()->number,
            500, null, null,
        ],
    ]);
});
