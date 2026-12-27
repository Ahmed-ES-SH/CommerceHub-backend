<?php

use App\Domain\Coupons\Actions\SaveCoupon;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use Carbon\CarbonImmutable;

/*
 * Adding, reading, changing and deleting one coupon (US-CPN-01, contracts/vendor.md §Coupons).
 */

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function percentageCouponPayload(array $changes = []): array
{
    return ['code' => 'KILN10', 'type' => 'percentage', 'percent_bps' => 1000, 'is_active' => true, ...$changes];
}

/**
 * @param  array<string, mixed>  $changes
 * @return array<string, mixed>
 */
function fixedCouponPayload(array $changes = []): array
{
    return ['code' => 'OFF5', 'type' => 'fixed', 'amount_cents' => 500, 'is_active' => true, ...$changes];
}

describe('US10 AC1 adding a coupon', function () {
    it('saves the terms with the code in capitals and the times in UTC without their fraction', function () {
        $this->travelTo(CarbonImmutable::parse('2026-12-27 14:30:00'));
        $store = actingAsSellerOf(Store::factory()->sellable()->create());

        $response = $this->postJson('/api/vendor/coupons', percentageCouponPayload([
            'code' => '  kiln10 ',
            'min_subtotal_cents' => 5000,
            'starts_at' => '2026-11-20T02:00:00.000+02:00',
            'expires_at' => '2026-12-31T23:59:59.999Z',
            'usage_limit' => 50,
            'store_id' => $store->id,
        ]));

        $coupon = $store->coupons()->sole();
        $response->assertCreated()->assertExactJson(['data' => [
            'id' => $coupon->id,
            'code' => 'KILN10',
            'type' => 'percentage',
            'amount_cents' => null,
            'percent_bps' => 1000,
            'min_subtotal_cents' => 5000,
            'starts_at' => '2026-11-20T00:00:00+00:00',
            'expires_at' => '2026-12-31T23:59:59+00:00',
            'usage_limit' => 50,
            'used_count' => 0,
            'is_active' => true,
            'status' => 'active',
        ]]);
        expect($coupon->expires_at->format('Y-m-d H:i:s.u'))->toBe('2026-12-31 23:59:59.000000');
    });

    it('takes each value up to its limit', function (array $payload, string $field, mixed $saved) {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $this->postJson('/api/vendor/coupons', $payload)->assertCreated()->assertJsonPath("data.{$field}", $saved);
    })->with([
        'a code of 3' => [fixedCouponPayload(['code' => 'a_-']), 'code', 'A_-'],
        'a code of 40' => [fixedCouponPayload(['code' => str_repeat('9', 40)]), 'code', str_repeat('9', 40)],
        'the smallest amount' => [fixedCouponPayload(['amount_cents' => 1]), 'amount_cents', 1],
        'the largest amount' => [fixedCouponPayload(['amount_cents' => 10_000_000_000]), 'amount_cents', 10_000_000_000],
        'the other type\'s value as null' => [fixedCouponPayload(['percent_bps' => null]), 'percent_bps', null],
        'the smallest percentage' => [percentageCouponPayload(['percent_bps' => 1]), 'percent_bps', 1],
        'the whole price' => [percentageCouponPayload(['percent_bps' => 10_000]), 'percent_bps', 10_000],
        'no minimum' => [fixedCouponPayload(['min_subtotal_cents' => 0]), 'min_subtotal_cents', 0],
        'the largest minimum' => [fixedCouponPayload(['min_subtotal_cents' => 10_000_000_000]), 'min_subtotal_cents', 10_000_000_000],
        'one use' => [fixedCouponPayload(['usage_limit' => 1]), 'usage_limit', 1],
        'the most uses' => [fixedCouponPayload(['usage_limit' => 1_000_000]), 'usage_limit', 1_000_000],
        'the first year' => [fixedCouponPayload(['starts_at' => '2000-01-01T00:00:00Z']), 'starts_at', '2000-01-01T00:00:00+00:00'],
        'the last year' => [fixedCouponPayload(['expires_at' => '9999-12-31T23:59:59.999999Z']), 'expires_at', '9999-12-31T23:59:59+00:00'],
        'an end in the past' => [fixedCouponPayload(['expires_at' => '2001-01-01T00:00:00+00:00']), 'status', 'expired'],
    ]);

    it('refuses a value outside its rules and saves nothing', function (array $payload, string $field) {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $this->postJson('/api/vendor/coupons', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseEmpty('coupons');
    })->with([
        'no code' => [fixedCouponPayload(['code' => '  ']), 'code'],
        'a code of 2' => [fixedCouponPayload(['code' => 'AB']), 'code'],
        'a code of 41' => [fixedCouponPayload(['code' => str_repeat('A', 41)]), 'code'],
        'a code with a space' => [fixedCouponPayload(['code' => 'OFF 5']), 'code'],
        'a code with another alphabet' => [fixedCouponPayload(['code' => 'ÄBC']), 'code'],
        'an unknown type' => [fixedCouponPayload(['type' => 'free_shipping']), 'type'],
        'a type that is not text' => [fixedCouponPayload(['type' => ['fixed']]), 'type'],
        'no amount' => [fixedCouponPayload(['amount_cents' => null]), 'amount_cents'],
        'an amount of nothing' => [fixedCouponPayload(['amount_cents' => 0]), 'amount_cents'],
        'an amount too large' => [fixedCouponPayload(['amount_cents' => 10_000_000_001]), 'amount_cents'],
        'a part of a cent' => [fixedCouponPayload(['amount_cents' => 1.5]), 'amount_cents'],
        'a percentage on a fixed coupon' => [fixedCouponPayload(['percent_bps' => 100]), 'percent_bps'],
        'an empty list as the other type\'s value' => [fixedCouponPayload(['percent_bps' => []]), 'percent_bps'],
        'no percentage' => [percentageCouponPayload(['percent_bps' => null]), 'percent_bps'],
        'a percentage of nothing' => [percentageCouponPayload(['percent_bps' => 0]), 'percent_bps'],
        'more than the whole price' => [percentageCouponPayload(['percent_bps' => 10_001]), 'percent_bps'],
        'an amount on a percentage coupon' => [percentageCouponPayload(['amount_cents' => 100]), 'amount_cents'],
        'a negative minimum' => [fixedCouponPayload(['min_subtotal_cents' => -1]), 'min_subtotal_cents'],
        'a minimum too large' => [fixedCouponPayload(['min_subtotal_cents' => 10_000_000_001]), 'min_subtotal_cents'],
        'no use' => [fixedCouponPayload(['usage_limit' => 0]), 'usage_limit'],
        'too many uses' => [fixedCouponPayload(['usage_limit' => 1_000_001]), 'usage_limit'],
        'no switch' => [fixedCouponPayload(['is_active' => null]), 'is_active'],
        'a day without a time' => [fixedCouponPayload(['starts_at' => '2026-12-01']), 'starts_at'],
        'a time without a zone' => [fixedCouponPayload(['expires_at' => '2026-12-01T10:00:00']), 'expires_at'],
        'a day that does not exist' => [fixedCouponPayload(['starts_at' => '2026-02-30T00:00:00Z']), 'starts_at'],
        'a year before 2000' => [fixedCouponPayload(['starts_at' => '1999-12-31T23:59:59Z']), 'starts_at'],
        'a year before 2000 in UTC' => [fixedCouponPayload(['starts_at' => '2000-01-01T00:00:00+01:00']), 'starts_at'],
        'a year after 9999 in UTC' => [fixedCouponPayload(['expires_at' => '9999-12-31T23:59:59-01:00']), 'expires_at'],
        'an end before the start' => [
            fixedCouponPayload(['starts_at' => '2026-12-02T00:00:00Z', 'expires_at' => '2026-12-01T00:00:00Z']), 'expires_at',
        ],
        'an end in the same second as the start' => [
            fixedCouponPayload(['starts_at' => '2026-12-01T00:00:00.100Z', 'expires_at' => '2026-12-01T00:00:00.900Z']), 'expires_at',
        ],
    ]);

    it('returns 409 for a code the store already has, while another store may use it', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        Coupon::factory()->for($store)->create(['code' => 'KILN10', 'is_active' => false]);
        Coupon::factory()->create(['code' => 'THEIRS']);

        $this->postJson('/api/vendor/coupons', percentageCouponPayload(['code' => 'kiln10']))
            ->assertConflict()
            ->assertJsonPath('code', 'COUPON_CODE_TAKEN');
        $this->postJson('/api/vendor/coupons', percentageCouponPayload(['code' => 'THEIRS']))->assertCreated();

        expect($store->coupons()->count())->toBe(2);
    });
});

describe('US10 changing a coupon', function () {
    it('changes only the sent fields, never the code, the type or the uses', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->fixed(500)->create([
            'code' => 'OFF5', 'min_subtotal_cents' => 2000, 'usage_limit' => 10, 'used_count' => 3,
        ]);

        $this->patchJson("/api/vendor/coupons/{$coupon->id}", [
            'amount_cents' => 700,
            'code' => 'OTHER',
            'type' => 'percentage',
            'percent_bps' => null,
            'used_count' => 0,
            'store_id' => $store->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.code', 'OFF5')
            ->assertJsonPath('data.type', 'fixed')
            ->assertJsonPath('data.amount_cents', 700)
            ->assertJsonPath('data.percent_bps', null)
            ->assertJsonPath('data.min_subtotal_cents', 2000)
            ->assertJsonPath('data.usage_limit', 10)
            ->assertJsonPath('data.used_count', 3)
            ->assertJsonPath('data.is_active', true);

        expect($coupon->fresh())->amount_cents->toBe(700)->used_count->toBe(3)->code->toBe('OFF5');
    });

    it('clears the optional terms with null', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create([
            'min_subtotal_cents' => 2000, 'usage_limit' => 10,
            'starts_at' => '2026-12-01 00:00:00', 'expires_at' => '2026-12-31 00:00:00',
        ]);

        $this->patchJson("/api/vendor/coupons/{$coupon->id}", [
            'min_subtotal_cents' => null, 'starts_at' => null, 'expires_at' => null, 'usage_limit' => null,
        ])->assertOk();

        expect($coupon->fresh())
            ->min_subtotal_cents->toBeNull()
            ->starts_at->toBeNull()
            ->expires_at->toBeNull()
            ->usage_limit->toBeNull();
    });

    it('refuses what a change may not send', function (array $payload, string $field) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->fixed(500)->create();

        $this->patchJson("/api/vendor/coupons/{$coupon->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        expect($coupon->fresh())->amount_cents->toBe(500)->is_active->toBeTrue();
    })->with([
        'no amount' => [['amount_cents' => null], 'amount_cents'],
        'the other type\'s value' => [['percent_bps' => 100], 'percent_bps'],
        'no switch' => [['is_active' => null], 'is_active'],
    ]);

    it('checks one changed date against the saved one, in UTC', function (array $payload) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create([
            'starts_at' => '2026-12-10 10:00:00', 'expires_at' => '2026-12-20 10:00:00',
        ]);

        $this->patchJson("/api/vendor/coupons/{$coupon->id}", $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('expires_at');

        expect($coupon->fresh())
            ->starts_at->toIso8601String()->toBe('2026-12-10T10:00:00+00:00')
            ->expires_at->toIso8601String()->toBe('2026-12-20T10:00:00+00:00');
    })->with([
        'a start after the saved end' => [['starts_at' => '2026-12-21T00:00:00Z']],
        'an end at the saved start' => [['expires_at' => '2026-12-10T10:00:00.999Z']],
        'an end before the saved start once in UTC' => [['expires_at' => '2026-12-10T11:00:00+02:00']],
    ]);

    it('saves a date that fits the saved one', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create(['starts_at' => '2026-12-10 10:00:00']);

        $this->patchJson("/api/vendor/coupons/{$coupon->id}", ['expires_at' => '2026-12-10T13:00:00+02:00'])
            ->assertOk()
            ->assertJsonPath('data.expires_at', '2026-12-10T11:00:00+00:00');
    });

    it('returns 422 for a limit below the uses and changes nothing', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create(['usage_limit' => 10, 'used_count' => 4]);

        $this->patchJson("/api/vendor/coupons/{$coupon->id}", ['usage_limit' => 3, 'is_active' => false])
            ->assertUnprocessable()
            ->assertExactJson([
                'code' => 'COUPON_LIMIT_TOO_LOW',
                'message' => 'This coupon was already used 4 times.',
                'errors' => null,
                'details' => ['used_count' => 4],
            ]);

        expect($coupon->fresh())->usage_limit->toBe(10)->is_active->toBeTrue();
    });

    it('takes a limit at or above the uses', function (int $limit, string $status) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create(['used_count' => 4]);

        $this->patchJson("/api/vendor/coupons/{$coupon->id}", ['usage_limit' => $limit])
            ->assertOk()
            ->assertJsonPath('data.status', $status);
    })->with([
        'at the uses' => [4, 'limit_reached'],
        'above them' => [5, 'active'],
    ]);

    it('compares the limit with the uses of the saved row, not with the coupon read before', function () {
        $coupon = Coupon::factory()->create(['usage_limit' => 10]);
        Coupon::query()->whereKey($coupon->id)->update(['used_count' => 2]);

        expect(fn () => app(SaveCoupon::class)->update($coupon, ['usage_limit' => 1]))
            ->toThrow(ApiException::class, 'This coupon was already used 2 times.');
    });
});

describe('US10 deleting a coupon', function () {
    it('deletes a coupon that no order points to, and frees its code', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create(['code' => 'KILN10']);

        $this->deleteJson("/api/vendor/coupons/{$coupon->id}", ['store_id' => $store->id])->assertNoContent();

        $this->assertModelMissing($coupon);
        $this->postJson('/api/vendor/coupons', percentageCouponPayload())->assertCreated();
    });

    it('turns off a coupon that an order points to, also when asked again', function (string $state) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create();
        Order::factory()->{$state}()->for($store)->create(['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);

        foreach ([1, 2] as $request) {
            $this->deleteJson("/api/vendor/coupons/{$coupon->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $coupon->id)
                ->assertJsonPath('data.is_active', false)
                ->assertJsonPath('data.status', 'off');
        }

        expect($coupon->fresh()->is_active)->toBeFalse();
    })->with([
        'an expired order' => ['expired'],
        'a paid order' => ['paid'],
    ]);
});

describe('US10 one coupon', function () {
    it('sends when its newest order that did not expire was placed', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create();

        $this->getJson("/api/vendor/coupons/{$coupon->id}")->assertOk()->assertJsonPath('data.last_used_at', null);

        orderWithCoupon($coupon, ['created_at' => '2026-12-01 10:00:00']);
        orderWithCoupon($coupon, ['created_at' => '2026-12-02 10:00:00']);
        Order::factory()->expired()->for($store)->create([
            'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'created_at' => '2026-12-03 10:00:00',
        ]);

        $this->getJson("/api/vendor/coupons/{$coupon->id}")
            ->assertOk()
            ->assertJsonPath('data.code', $coupon->code)
            ->assertJsonPath('data.last_used_at', '2026-12-02T10:00:00+00:00');
    });
});

describe('US10 who may change coupons', function () {
    it('returns 404 for another store\'s coupon and leaves it alone', function (string $method, string $path) {
        actingAsSellerOf(Store::factory()->sellable()->create());
        $foreign = Coupon::factory()->fixed(500)->create();

        $this->json($method, str_replace('{id}', (string) $foreign->id, $path), ['amount_cents' => 700])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($foreign->fresh())->amount_cents->toBe(500)->is_active->toBeTrue();
    })->with([
        'reading it' => ['GET', '/api/vendor/coupons/{id}'],
        'changing it' => ['PATCH', '/api/vendor/coupons/{id}'],
        'deleting it' => ['DELETE', '/api/vendor/coupons/{id}'],
        'an example of it' => ['GET', '/api/vendor/coupons/example?type=fixed&amount_cents=100&coupon_id={id}'],
    ]);

    it('returns 409 STORE_CHANGED for a change sent for another store', function (string $method, string $path) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->fixed(500)->create();

        $this->json($method, str_replace('{id}', (string) $coupon->id, $path), [
            ...fixedCouponPayload(), 'amount_cents' => 700, 'store_id' => $store->id + 1,
        ])
            ->assertConflict()
            ->assertJsonPath('code', 'STORE_CHANGED');

        expect($store->coupons()->sole()->amount_cents)->toBe(500);
    })->with([
        'adding' => ['POST', '/api/vendor/coupons'],
        'changing' => ['PATCH', '/api/vendor/coupons/{id}'],
        'deleting' => ['DELETE', '/api/vendor/coupons/{id}'],
    ]);

    it('lets a suspended store read its coupons but not change them', function () {
        $store = actingAsSellerOf(Store::factory()->suspended()->create());
        $coupon = Coupon::factory()->for($store)->fixed(500)->create();

        $this->getJson('/api/vendor/coupons')->assertOk()->assertJsonPath('data.0.id', $coupon->id);
        $this->getJson("/api/vendor/coupons/{$coupon->id}")->assertOk();
        $this->getJson("/api/vendor/coupons/example?type=fixed&amount_cents=100&coupon_id={$coupon->id}")->assertOk();

        $this->postJson('/api/vendor/coupons', fixedCouponPayload())->assertForbidden()->assertJsonPath('code', 'STORE_NOT_WRITABLE');
        $this->patchJson("/api/vendor/coupons/{$coupon->id}", ['amount_cents' => 700])->assertForbidden();
        $this->deleteJson("/api/vendor/coupons/{$coupon->id}")->assertForbidden();
        expect($store->coupons()->sole()->amount_cents)->toBe(500);
    });

    it('lets a store that is not live yet, and the demo seller, add, change and delete', function (Closure $makeStore) {
        $store = actingAsSellerOf($makeStore());

        $id = $this->postJson('/api/vendor/coupons', fixedCouponPayload())->assertCreated()->json('data.id');
        $this->patchJson("/api/vendor/coupons/{$id}", ['is_active' => false])->assertOk();
        $this->deleteJson("/api/vendor/coupons/{$id}")->assertNoContent();

        expect($store->coupons()->count())->toBe(0);
    })->with([
        'pending' => [fn (): Store => Store::factory()->pending()->create()],
        'rejected' => [fn (): Store => Store::factory()->rejected()->create()],
        'the demo store' => [fn (): Store => Store::factory()->sellable()->for(User::factory()->demo(DemoRole::Vendor), 'owner')->create()],
    ]);
});
