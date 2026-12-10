<?php

namespace App\Domain\Payments;

use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Data\RefundRequest;
use App\Domain\Payments\Exceptions\InvalidWebhookEvent;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use Closure;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Exception\UnexpectedValueException;
use Stripe\StripeClient;
use Stripe\Webhook;

/**
 * The only class that calls Stripe (research R6). Callers pass domain request objects; this class
 * maps them to stripe-php. Every write carries the request's idempotency key, and callers never
 * invoke it inside a database transaction.
 */
class StripeGateway
{
    public function __construct(private readonly StripeClient $stripe) {}

    /**
     * @return array{id: string, url: string}
     *
     * @throws PaymentProviderUnavailable
     */
    public function createCheckoutSession(CheckoutSessionRequest $request): array
    {
        $orderMetadata = ['order_id' => (string) $request->orderId];

        $session = $this->call(fn () => $this->stripe->checkout->sessions->create([
            'mode' => 'payment',
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'usd',
                    'unit_amount' => $request->amountCents,
                    'product_data' => ['name' => "Order #{$request->orderNumber}"],
                ],
            ]],
            'payment_intent_data' => ['metadata' => $orderMetadata],
            'payment_method_configuration' => $request->paymentMethodConfigurationId,
            'client_reference_id' => $request->orderNumber,
            'metadata' => $orderMetadata,
            'expires_at' => $request->expiresAt->getTimestamp(),
            'success_url' => $request->successUrl,
        ], ['idempotency_key' => $request->idempotencyKey]));

        return ['id' => $session->id, 'url' => $session->url];
    }

    /**
     * @throws PaymentProviderUnavailable
     */
    public function expireCheckoutSession(ExpireSessionRequest $request): void
    {
        $this->call(fn () => $this->stripe->checkout->sessions->expire(
            $request->checkoutSessionId,
            null,
            ['idempotency_key' => $request->idempotencyKey],
        ));
    }

    /**
     * @return string the Stripe refund id
     *
     * @throws PaymentProviderUnavailable
     */
    public function createRefund(RefundRequest $request): string
    {
        $refund = $this->call(fn () => $this->stripe->refunds->create([
            'payment_intent' => $request->paymentIntentId,
            'metadata' => ['order_id' => (string) $request->orderId],
        ], ['idempotency_key' => $request->idempotencyKey]));

        return $refund->id;
    }

    /**
     * Verifies the Stripe-Signature header with the platform webhook secret, then parses the event.
     *
     * @throws InvalidWebhookEvent
     */
    public function constructEvent(string $payload, string $signature): Event
    {
        $secret = (string) config('services.stripe.webhook_secret');

        if ($secret === '') {
            throw new InvalidWebhookEvent('No Stripe webhook signing secret is configured.');
        }

        try {
            return Webhook::constructEvent($payload, $signature, $secret);
        } catch (SignatureVerificationException|UnexpectedValueException $exception) {
            throw new InvalidWebhookEvent($exception->getMessage(), previous: $exception);
        }
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $stripeCall
     * @return TResult
     *
     * @throws PaymentProviderUnavailable
     */
    private function call(Closure $stripeCall): mixed
    {
        try {
            return $stripeCall();
        } catch (ApiErrorException $exception) {
            throw new PaymentProviderUnavailable($exception);
        }
    }
}
