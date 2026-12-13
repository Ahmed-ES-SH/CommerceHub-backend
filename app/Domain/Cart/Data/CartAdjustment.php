<?php

namespace App\Domain\Cart\Data;

use App\Domain\Cart\Enums\CartAdjustmentType;

/**
 * One change made to a cart line, reported to the shopper. `toQuantity` is 0 for a removed line.
 */
final readonly class CartAdjustment
{
    public function __construct(
        public int $variantId,
        public CartAdjustmentType $type,
        public int $fromQuantity,
        public int $toQuantity = 0,
    ) {}
}
