<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;

/*
 * Paying with a coupon (US-CHK-01 AC5, US-CPN-02, FR-035): the quote and the order carry the same
 * discount, and the order takes one use. Only StripeGateway is mocked.
 */

describe('US10 the quote with a coupon', function () {
    it('returns the discounted totals, the coupon and the lost free shipping', function () {
        [, $store] = shopperAtCheckout(priceCents: 16100);
        Coupon::factory()->for($store)->percentage(1000)->create(['code' => 'KILN10', 'min_subtotal_cents' => 5000]);

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=KILN10")
            ->assertOk()
            ->assertJsonPath('data.totals', [
                'subtotal_cents' => 32200,
                'discount_cents' => 3220,
                'shipping_cents' => 1500,
                'tax_cents' => 4057,
                'grand_total_cents' => 34537,
            ])
            ->assertJsonPath('data.coupon', [
                'code' => 'KILN10',
                'applied' => true,
                'reason' => null,
                'type' => 'percentage',
                'percent_bps' => 1000,
                'amount_cents' => null,
                'min_subtotal_cents' => 5000,
                'below_free_shipping_notice' => true,
            ]);
    });

    it('reads the code without outer spaces and in any case', function (string $query, ?string $code, int $discountCents) {
        [, $store] = shopperAtCheckout();
        Coupon::factory()->for($store)->fixed(1000)->create(['code' => 'KILN10']);

        $this->getJson("/api/checkout/{$store->slug}/quote{$query}")
            ->assertOk()
            ->assertJsonPath('data.coupon.code', $code)
            ->assertJsonPath('data.totals.discount_cents', $discountCents);
    })->with([
        'spaces and small letters' => ['?coupon=%20kiln10%20', 'KILN10', 1000],
        'nothing sent' => ['', null, 0],
        'only spaces' => ['?coupon=%20%20', null, 0],
        'not text' => ['?coupon[]=KILN10', null, 0],
    ]);
});

describe('US10 an order with a coupon', function () {
    it('keeps the discount the quote showed, takes one use and charges that total', function () {
        [, $store, $stripe] = shopperAtCheckout(priceCents: 16100);
        $coupon = Coupon::factory()->for($store)->percentage(1000)->create(['code' => 'KILN10']);

        checkOutWithCode($store, ' kiln10 ')->assertCreated();

        expect(Order::query()->sole())
            ->coupon_id->toBe($coupon->id)
            ->coupon_code->toBe('KILN10')
            ->subtotal_cents->toBe(32200)
            ->discount_cents->toBe(3220)
            ->shipping_cents->toBe(1500)
            ->tax_cents->toBe(4057)
            ->grand_total_cents->toBe(34537)
            ->platform_fee_cents->toBe(1449);
        expect($stripe->requests[0]->amountCents)->toBe(34537);
        expectCouponUses($coupon, 1);
    });

    it('returns 422 VALIDATION_FAILED for a coupon_code that is not text', function () {
        [, $store] = shopperAtCheckout();

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress(), 'coupon_code' => ['KILN10']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('coupon_code');

        $this->assertDatabaseEmpty('orders');
    });

    it('is reused only for the same code, and replaced when the code is added, removed or changed', function () {
        [, $store] = shopperAtCheckout();
        $first = Coupon::factory()->for($store)->fixed(1000)->create(['code' => 'FIRST']);
        $second = Coupon::factory()->for($store)->fixed(1000)->create(['code' => 'SECOND']);

        checkOutWithCode($store, 'FIRST')->assertCreated();
        checkOutWithCode($store, null)->assertCreated();
        checkOutWithCode($store, 'FIRST')->assertCreated();
        checkOutWithCode($store, 'SECOND')->assertCreated();
        checkOutWithCode($store, 'second')->assertOk()->assertJsonPath('data.reused', true);

        expect(Order::query()->where('status', OrderStatus::PendingPayment)->sole()->coupon_id)->toBe($second->id);
        expectCouponUses($first, 0);
        expectCouponUses($second, 1);
    });

    it('does not count the shopper\'s own unpaid order against the limit', function () {
        [$shopper, $store] = shopperAtCheckout();
        $coupon = Coupon::factory()->for($store)->create(['code' => 'ONCE', 'usage_limit' => 1]);
        checkOutWithCode($store, 'ONCE')->assertCreated();

        $this->getJson("/api/checkout/{$store->slug}/quote?coupon=ONCE")->assertOk()->assertJsonPath('data.coupon.applied', true);
        checkOutWithCode($store, 'ONCE')->assertOk()->assertJsonPath('data.reused', true);
        CartItem::query()->where('user_id', $shopper->id)->update(['quantity' => 3]);
        checkOutWithCode($store, 'ONCE')->assertCreated();

        expectCouponUses($coupon, 1);
    });

    it('is replaced with the coupon as it is now when the coupon changed', function () {
        [, $store] = shopperAtCheckout();
        $coupon = Coupon::factory()->for($store)->percentage(1000)->create(['code' => 'KILN10']);
        checkOutWithCode($store, 'KILN10')->assertCreated();
        $coupon->update(['percent_bps' => 2000]);

        checkOutWithCode($store, 'KILN10')->assertCreated()->assertJsonPath('data.reused', false);

        [$oldOrder, $newOrder] = Order::query()->orderBy('id')->get()->all();
        expect($oldOrder)->status->toBe(OrderStatus::Expired)->discount_cents->toBe(2800)
            ->and($newOrder)->status->toBe(OrderStatus::PendingPayment)->discount_cents->toBe(5600);
        expectCouponUses($coupon, 1);
    });
});
