<?php

namespace App\Domain\Payments\Data;

use App\Domain\Orders\Models\Order;
use Carbon\CarbonImmutable;

/**
 * Everything Stripe needs to open a Checkout Session for one order on the platform account.
 */
final readonly class CheckoutSessionRequest
{
    public function __construct(
        public string $idempotencyKey,
        public int $orderId,
        public string $orderNumber,
        public int $amountCents,
        public string $paymentMethodConfigurationId,
        public CarbonImmutable $expiresAt,
        public string $successUrl,
        public string $cancelUrl,
        public bool $mayBeDeletedByDemoReset,
    ) {}

    public static function forOrder(Order $order, CheckoutPages $pages, string $paymentMethodConfigurationId): self
    {
        return new self(
            idempotencyKey: "checkout-order-{$order->id}",
            orderId: $order->id,
            orderNumber: $order->number,
            amountCents: $order->grand_total_cents,
            paymentMethodConfigurationId: $paymentMethodConfigurationId,
            expiresAt: CarbonImmutable::now()->addMinutes(config('commerce.checkout_session_minutes')),
            successUrl: $pages->successUrl($order->number),
            cancelUrl: $pages->cancelUrl($order->number),
            mayBeDeletedByDemoReset: $order->mayBeDeletedByDemoReset(),
        );
    }
}
