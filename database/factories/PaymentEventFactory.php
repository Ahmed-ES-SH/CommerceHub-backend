<?php

namespace Database\Factories;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PaymentEvent>
 */
#[UseModel(PaymentEvent::class)]
class PaymentEventFactory extends Factory
{
    /**
     * Define the model's default state: an unprocessed platform event of a type nobody handles.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $eventId = 'evt_'.Str::random(24);

        return [
            'stripe_event_id' => $eventId,
            'type' => 'customer.created',
            'livemode' => false,
            'payload' => ['id' => $eventId, 'object' => 'event', 'type' => 'customer.created', 'data' => ['object' => []]],
            'stripe_created_at' => now(),
            'attempts' => 0,
        ];
    }

    /**
     * A `checkout.session.completed` event that pays the order's full grand total.
     */
    public function checkoutCompleted(Order $order): static
    {
        return $this->state(function (array $attributes) use ($order) {
            $session = [
                'id' => $order->stripe_checkout_session_id ?? 'cs_test_'.Str::random(24),
                'object' => 'checkout.session',
                'amount_total' => $order->grand_total_cents,
                'currency' => 'usd',
                'client_reference_id' => $order->number,
                'metadata' => ['order_id' => (string) $order->id],
                'payment_intent' => 'pi_'.Str::random(24),
                'payment_status' => 'paid',
                'status' => 'complete',
            ];

            return [
                'type' => 'checkout.session.completed',
                'object_type' => 'checkout.session',
                'object_id' => $session['id'],
                'order_id' => $order->id,
                'store_id' => $order->store_id,
                'payload' => [
                    'id' => $attributes['stripe_event_id'],
                    'object' => 'event',
                    'type' => 'checkout.session.completed',
                    'livemode' => false,
                    'data' => ['object' => $session],
                ],
            ];
        });
    }
}
