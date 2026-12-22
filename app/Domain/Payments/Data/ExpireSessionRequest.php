<?php

namespace App\Domain\Payments\Data;

use App\Domain\Orders\Models\Order;
use Illuminate\Support\Str;

/**
 * Closes an order's open Checkout Session so it can no longer be paid. Each request is a new attempt with
 * its own key: Stripe repeats a key's saved answer, errors included, for at least 24 hours.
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
            idempotencyKey: "expire-session-{$order->id}-".Str::random(16),
            checkoutSessionId: $order->stripe_checkout_session_id,
            orderNumber: $order->number,
        );
    }
}
