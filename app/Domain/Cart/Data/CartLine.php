<?php

namespace App\Domain\Cart\Data;

use App\Domain\Catalog\Models\ProductVariant;

/**
 * A cart line at live prices. `available` is what this shopper could buy now, which may be less
 * than `quantity`: adding to the cart reserves nothing (spec §7.3).
 */
final readonly class CartLine
{
    public function __construct(
        public ProductVariant $variant,
        public int $quantity,
        public int $available,
    ) {}

    public function totalCents(): int
    {
        return $this->variant->price_cents * $this->quantity;
    }

    public function allowedTotalCents(): int
    {
        return $this->variant->price_cents * $this->allowedQuantity();
    }

    /**
     * The quantity the shopper may keep: at most what is available and the per-variant maximum.
     */
    public function allowedQuantity(): int
    {
        return max(0, min($this->quantity, $this->available, config('commerce.cart_max_quantity')));
    }
}
