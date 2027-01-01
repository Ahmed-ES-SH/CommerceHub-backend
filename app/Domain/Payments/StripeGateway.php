<?php

namespace App\Domain\Payments;

use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Data\RefundRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\InvalidWebhookEvent;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use Closure;
use Stripe\Checkout\Session;
use Stripe\Event;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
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
    /**
     * The metadata key that marks the Stripe objects of an order that the demo reset may delete.
     */
    public const string DemoResetMark = 'demo_reset';

    public function __construct(private readonly StripeClient $stripe) {}

    /**
     * @return array{id: string, url: string}
     *
     * @throws PaymentProviderUnavailable
     */
    public function createCheckoutSession(CheckoutSessionRequest $request): array
    {
        $orderMetadata = $this->orderMetadata($request);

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
            'cancel_url' => $request->cancelUrl,
        ], ['idempotency_key' => $request->idempotencyKey]));

        return ['id' => $session->id, 'url' => $session->url];
    }

    /**
     * Closes the session so it can no longer be paid. A session that already expired is fine.
     *
     * @throws CheckoutSessionCompleted when the shopper has already paid
     * @throws PaymentProviderUnavailable
     */
    public function expireCheckoutSession(ExpireSessionRequest $request): void
    {
        try {
            $this->call(fn () => $this->stripe->checkout->sessions->expire(
                $request->checkoutSessionId,
                null,
                ['idempotency_key' => $request->idempotencyKey],
            ));
        } catch (PaymentProviderUnavailable $exception) {
            if (! $exception->getPrevious() instanceof InvalidRequestException) {
                throw $exception;
            }

            $this->ensureSessionExpired($request, $exception);
        }
    }

    /**
     * Stripe refuses to expire a session that is not open; its status says which way it ended.
     *
     * @throws CheckoutSessionCompleted
     * @throws PaymentProviderUnavailable
     */
    private function ensureSessionExpired(ExpireSessionRequest $request, PaymentProviderUnavailable $refusal): void
    {
        $session = $this->call(fn () => $this->stripe->checkout->sessions->retrieve($request->checkoutSessionId));

        match ($session->status) {
            Session::STATUS_EXPIRED => null,
            Session::STATUS_COMPLETE => throw new CheckoutSessionCompleted($request->orderNumber, $refusal),
            default => throw $refusal,
        };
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
            'metadata' => $this->orderMetadata($request),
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
     * @return array<string, string>
     */
    private function orderMetadata(CheckoutSessionRequest|RefundRequest $request): array
    {
        $metadata = ['order_id' => (string) $request->orderId];

        return $request->mayBeDeletedByDemoReset ? [...$metadata, self::DemoResetMark => '1'] : $metadata;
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
