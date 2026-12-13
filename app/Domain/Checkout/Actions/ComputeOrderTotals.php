<?php

namespace App\Domain\Checkout\Actions;

use App\Domain\Checkout\Data\OrderTotals;
use App\Support\Money;

/**
 * The only place order amounts are computed (FR-022, spec §8.2, research R10). Tax and platform
 * fee are rounded once per order, never per line.
 */
class ComputeOrderTotals
{
    private const int BasisPointsPerUnit = 10_000;

    public function handle(int $subtotalCents): OrderTotals
    {
        $taxRateBps = config('commerce.tax_bps');
        $platformFeeBps = config('commerce.platform_fee_bps');

        $shippingCents = $subtotalCents >= config('commerce.free_shipping_threshold_cents') ? 0 : config('commerce.shipping_cents');
        $taxCents = Money::roundHalfUp($subtotalCents * $taxRateBps, self::BasisPointsPerUnit);

        return new OrderTotals(
            subtotalCents: $subtotalCents,
            shippingCents: $shippingCents,
            taxCents: $taxCents,
            grandTotalCents: $subtotalCents + $shippingCents + $taxCents,
            platformFeeCents: Money::roundHalfUp($subtotalCents * $platformFeeBps, self::BasisPointsPerUnit),
            taxRateBps: $taxRateBps,
            platformFeeBps: $platformFeeBps,
        );
    }
}
