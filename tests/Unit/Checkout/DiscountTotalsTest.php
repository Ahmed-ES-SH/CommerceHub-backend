<?php

use App\Domain\Checkout\Actions\ComputeOrderTotals;
use App\Domain\Coupons\Data\Discount;
use App\Domain\Coupons\Enums\CouponType;
use Tests\TestCase;

/*
 * Order totals with a discount (spec §8.2 and §8.3, FR-035). Boots the app only to read the platform
 * rates from config/commerce.php; no database.
 */

pest()->extend(TestCase::class);

describe('US10 order totals with a discount', function () {
    it('computes the worked example of spec §8.3', function () {
        $totals = (new ComputeOrderTotals)->handle(28000, new Discount(CouponType::Percentage, 1000));

        expect($totals)
            ->subtotalCents->toBe(28000)
            ->discountCents->toBe(2800)
            ->shippingCents->toBe(1500)
            ->taxCents->toBe(3528)
            ->grandTotalCents->toBe(30228)
            ->platformFeeCents->toBe(1260)
            ->lostFreeShipping->toBeFalse();
    });

    it('rounds a percentage half up, once for the order', function (int $subtotalCents, int $percentBps, int $discountCents) {
        $totals = (new ComputeOrderTotals)->handle($subtotalCents, new Discount(CouponType::Percentage, $percentBps));

        expect($totals->discountCents)->toBe($discountCents);
    })->with([
        '12.5% of 19.99' => [1999, 1250, 250],
        'exactly half a cent' => [100, 50, 1],
        'below half a cent' => [100, 49, 0],
        'ten units at the highest price' => [100_000_000_000, 9999, 99_990_000_000],
    ]);

    it('never takes off more than the subtotal and leaves only the shipping to pay', function (CouponType $type, int $value) {
        $totals = (new ComputeOrderTotals)->handle(3000, new Discount($type, $value));

        expect($totals)
            ->discountCents->toBe(3000)
            ->taxCents->toBe(0)
            ->platformFeeCents->toBe(0)
            ->grandTotalCents->toBe(1500);
    })->with([
        'a larger fixed amount' => [CouponType::Fixed, 5000],
        '100%' => [CouponType::Percentage, 10000],
    ]);

    it('decides free shipping from the items after the discount', function (
        int $subtotalCents,
        CouponType $type,
        int $value,
        int $shippingCents,
        int $grandTotalCents,
        bool $lostFreeShipping,
    ) {
        $totals = (new ComputeOrderTotals)->handle($subtotalCents, new Discount($type, $value));

        expect($totals)
            ->shippingCents->toBe($shippingCents)
            ->grandTotalCents->toBe($grandTotalCents)
            ->lostFreeShipping->toBe($lostFreeShipping);
    })->with([
        'dropped below the free shipping limit' => [32200, CouponType::Percentage, 1000, 1500, 34537, true],
        'still exactly at the limit' => [31000, CouponType::Fixed, 1000, 0, 34200, false],
    ]);
});
