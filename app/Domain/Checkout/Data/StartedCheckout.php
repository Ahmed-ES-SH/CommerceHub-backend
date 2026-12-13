<?php

namespace App\Domain\Checkout\Data;

use App\Domain\Orders\Models\Order;

/**
 * The pending order to pay, and whether it already existed (FR-023).
 */
final readonly class StartedCheckout
{
    public function __construct(
        public Order $order,
        public bool $isReused,
    ) {}
}
