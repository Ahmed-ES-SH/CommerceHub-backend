<?php

namespace App\Domain\Payments\Data;

use App\Domain\Orders\Models\Order;

/**
 * A full refund of an order's payment on the platform account.
 */
final readonly class RefundRequest
{
    public function __construct(
        public string $idempotencyKey,
        public int $orderId,
        public string $paymentIntentId,
        public bool $mayBeDeletedByDemoReset,
    ) {}

    public static function forOrder(Order $order): self
    {
        return new self(
            idempotencyKey: "refund-order-{$order->id}",
            orderId: $order->id,
            paymentIntentId: $order->stripe_payment_intent_id,
            mayBeDeletedByDemoReset: $order->mayBeDeletedByDemoReset(),
        );
    }
}
