<?php

namespace App\Domain\Checkout\Actions;

use App\Domain\Checkout\Data\OrderTotals;
use App\Domain\Coupons\Data\Discount;
use App\Domain\Coupons\Enums\CouponType;
use App\Support\Money;

/**
 * The only place order amounts are computed (FR-022, spec §8.2, research R10). The discount comes
 * off first, and shipping, tax and platform fee count from what is left. Discount, tax and fee are
 * rounded once per order, never per line.
 */
class ComputeOrderTotals
{
    private const int BasisPointsPerUnit = 10_000;

    public function handle(int $subtotalCents, ?Discount $discount = null): OrderTotals
    {
        $taxRateBps = config('commerce.tax_bps');
        $platformFeeBps = config('commerce.platform_fee_bps');
        $freeShippingFromCents = config('commerce.free_shipping_threshold_cents');

        $discountCents = $this->discountCents($subtotalCents, $discount);
        $discountedCents = $subtotalCents - $discountCents;
        $shippingCents = $discountedCents >= $freeShippingFromCents ? 0 : config('commerce.shipping_cents');
        $taxCents = Money::roundHalfUp($discountedCents * $taxRateBps, self::BasisPointsPerUnit);

        return new OrderTotals(
            subtotalCents: $subtotalCents,
            discountCents: $discountCents,
            shippingCents: $shippingCents,
            taxCents: $taxCents,
            grandTotalCents: $discountedCents + $shippingCents + $taxCents,
            platformFeeCents: Money::roundHalfUp($discountedCents * $platformFeeBps, self::BasisPointsPerUnit),
            taxRateBps: $taxRateBps,
            platformFeeBps: $platformFeeBps,
            lostFreeShipping: $subtotalCents >= $freeShippingFromCents && $discountedCents < $freeShippingFromCents,
        );
    }

    private function discountCents(int $subtotalCents, ?Discount $discount): int
    {
        if ($discount === null) {
            return 0;
        }

        $cents = match ($discount->type) {
            CouponType::Fixed => $discount->value,
            CouponType::Percentage => Money::roundHalfUp($subtotalCents * $discount->value, self::BasisPointsPerUnit),
        };

        return min($cents, $subtotalCents);
    }
}
