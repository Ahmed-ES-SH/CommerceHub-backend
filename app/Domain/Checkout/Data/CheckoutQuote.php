<?php

namespace App\Domain\Checkout\Data;

use App\Domain\Cart\Data\CartStoreGroup;

/**
 * What checking out one store's cart costs right now.
 */
final readonly class CheckoutQuote
{
    public function __construct(
        public CartStoreGroup $cart,
        public OrderTotals $totals,
    ) {}
}
