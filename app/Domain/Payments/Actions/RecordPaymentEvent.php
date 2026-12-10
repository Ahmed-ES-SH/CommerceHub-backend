<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Support\Carbon;
use Stripe\Event;

/**
 * Stores a verified Stripe event once per `stripe_event_id` (research R7):
 * `INSERT … ON CONFLICT (stripe_event_id) DO NOTHING`, so a redelivery adds no row.
 */
class RecordPaymentEvent
{
    /**
     * Returns the stored row, the existing one on a redelivery, so the caller can see whether
     * it still waits for processing.
     */
    public function handle(Event $event): PaymentEvent
    {
        $payload = $event->toArray();
        PaymentEvent::query()->insertOrIgnore($this->rowFor($payload));

        return PaymentEvent::query()->where('stripe_event_id', $payload['id'])->sole();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function rowFor(array $payload): array
    {
        $stripeObject = $payload['data']['object'] ?? [];
        $order = $this->orderFor($stripeObject['metadata']['order_id'] ?? null);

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

    private function orderFor(mixed $orderId): ?Order
    {
        if (! is_numeric($orderId)) {
            return null;
        }

        return Order::query()->select(['id', 'store_id'])->find((int) $orderId);
    }
}
