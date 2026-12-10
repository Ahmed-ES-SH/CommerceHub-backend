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
        public ?string $paymentMethodConfigurationId,
        public CarbonImmutable $expiresAt,
        public string $successUrl,
    ) {}

    public static function forOrder(Order $order): self
    {
        return new self(
            idempotencyKey: "checkout-order-{$order->id}",
            orderId: $order->id,
            orderNumber: $order->number,
            amountCents: $order->grand_total_cents,
            paymentMethodConfigurationId: config('services.stripe.payment_method_configuration'),
            expiresAt: CarbonImmutable::now()->addMinutes(config('commerce.checkout_session_minutes')),
            successUrl: str_replace('{number}', $order->number, config('commerce.checkout_return_url')),
        );
    }
}
