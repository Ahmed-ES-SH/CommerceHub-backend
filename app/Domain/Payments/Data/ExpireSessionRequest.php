<?php

namespace App\Domain\Payments\Data;

use App\Domain\Orders\Models\Order;

/**
 * Closes an order's open Checkout Session so it can no longer be paid (abandon, replace, suspend).
 */
final readonly class ExpireSessionRequest
{
    public function __construct(
        public string $idempotencyKey,
        public string $checkoutSessionId,
        public string $orderNumber,
    ) {}

    public static function forOrder(Order $order): self
    {
        return new self(
            idempotencyKey: "expire-session-{$order->id}",
            checkoutSessionId: $order->stripe_checkout_session_id,
            orderNumber: $order->number,
        );
    }
}
