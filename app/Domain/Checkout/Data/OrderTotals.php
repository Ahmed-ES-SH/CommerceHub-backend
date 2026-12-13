<?php

namespace App\Domain\Checkout\Data;

/**
 * The amounts of one order in integer cents, with the rates they were computed with (spec §8.2).
 * Snapshotted on the order.
 */
final readonly class OrderTotals
{
    public function __construct(
        public int $subtotalCents,
        public int $shippingCents,
        public int $taxCents,
        public int $grandTotalCents,
        public int $platformFeeCents,
        public int $taxRateBps,
        public int $platformFeeBps,
    ) {}
}
