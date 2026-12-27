<?php

namespace App\Domain\Checkout\Data;

/**
 * The amounts of one order in integer cents, with the rates they were computed with (spec §8.2).
 * Snapshotted on the order.
 */
final readonly class OrderTotals
{
    /**
     * @param  bool  $lostFreeShipping  the items reached free shipping before the discount and not after it
     */
    public function __construct(
        public int $subtotalCents,
        public int $discountCents,
        public int $shippingCents,
        public int $taxCents,
        public int $grandTotalCents,
        public int $platformFeeCents,
        public int $taxRateBps,
        public int $platformFeeBps,
        public bool $lostFreeShipping,
    ) {}

    /**
     * The amounts an answer shows of these totals.
     *
     * @return array{subtotal_cents: int, discount_cents: int, shipping_cents: int, tax_cents: int, grand_total_cents: int}
     */
    public function amounts(): array
    {
        return [
            'subtotal_cents' => $this->subtotalCents,
            'discount_cents' => $this->discountCents,
            'shipping_cents' => $this->shippingCents,
            'tax_cents' => $this->taxCents,
            'grand_total_cents' => $this->grandTotalCents,
        ];
    }
}
