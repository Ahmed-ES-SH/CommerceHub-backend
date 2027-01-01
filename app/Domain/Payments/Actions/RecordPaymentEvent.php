<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Stripe\Event;
use Stripe\Refund;

/**
 * Stores a verified Stripe event once per `stripe_event_id` (research R7):
 * `INSERT … ON CONFLICT (stripe_event_id) DO NOTHING`, so a redelivery adds no row.
 */
class RecordPaymentEvent
{
    private const string FOREIGN_KEY_VIOLATION = '23503';

    /**
     * Returns the stored row, the existing one on a redelivery, so the caller can see whether
     * it still waits for processing. Call it outside a transaction, which a refused insert would abort.
     */
    public function handle(Event $event): PaymentEvent
    {
        $payload = $event->toArray();

        try {
            $this->insertUnlessStored($payload);
        } catch (QueryException $exception) {
            if ($exception->getCode() !== self::FOREIGN_KEY_VIOLATION) {
                throw $exception;
            }

            // The demo reset deleted the order after it was looked up. This time none is found.
            $this->insertUnlessStored($payload);
        }

        return PaymentEvent::query()->where('stripe_event_id', $payload['id'])->sole();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function insertUnlessStored(array $payload): void
    {
        PaymentEvent::query()->insertOrIgnore($this->rowFor($payload));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function rowFor(array $payload): array
    {
        $stripeObject = $payload['data']['object'] ?? [];
        $order = $this->orderFor($stripeObject);

        return [
            'stripe_event_id' => $payload['id'],
            'type' => $payload['type'],
            'api_version' => $payload['api_version'] ?? null,
            'livemode' => (bool) ($payload['livemode'] ?? false),
            'object_type' => $stripeObject['object'] ?? null,
            'object_id' => $stripeObject['id'] ?? null,
            'order_id' => $order?->id,
            'store_id' => $order?->store_id,
            'payload' => json_encode($payload),
            'stripe_created_at' => $this->createdAt($payload['created']),
        ];
    }

    /**
     * Stripe snapshot events provide a Unix creation timestamp.
     */
    private function createdAt(int $created): Carbon
    {
        return Carbon::createFromTimestamp($created);
    }

    /**
     * The order named in our metadata. A refund made by hand has none, so the payment it returns finds the
     * order. Only refunds do that: a Checkout Session names a payment too, but must name its order itself.
     *
     * @param  array<string, mixed>  $stripeObject
     */
    private function orderFor(array $stripeObject): ?Order
    {
        $orders = Order::query()->select(['id', 'store_id']);
        $orderId = $stripeObject['metadata']['order_id'] ?? null;
        $order = is_numeric($orderId) ? $orders->clone()->find((int) $orderId) : null;

        if ($order !== null || ($stripeObject['object'] ?? null) !== Refund::OBJECT_NAME || ! isset($stripeObject['payment_intent'])) {
            return $order;
        }

        return $orders->firstWhere('stripe_payment_intent_id', $stripeObject['payment_intent']);
    }
}
