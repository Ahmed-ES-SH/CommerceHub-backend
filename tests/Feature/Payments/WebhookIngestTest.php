<?php

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * Webhook ingest (FR-028, research R7): verify, store once, queue processing, answer 200 fast.
 */

/**
 * POSTs a raw Stripe event to a webhook endpoint, signed with the given secret.
 *
 * @param  array<string, mixed>  $event
 */
function postStripeEvent(string $uri, array $event, string $secret): TestResponse
{
    $payload = json_encode($event);

    return test()->call('POST', $uri, server: [
        'HTTP_STRIPE_SIGNATURE' => stripeSignature($payload, $secret),
        'CONTENT_TYPE' => 'application/json',
    ], content: $payload);
}

/**
 * @return array<string, mixed>
 */
function checkoutCompletedEvent(Order $order, string $eventId = 'evt_test_1', bool $livemode = false): array
{
    return [
        'id' => $eventId,
        'object' => 'event',
        'type' => 'checkout.session.completed',
        'api_version' => '2026-11-17.clover',
        'created' => 1_765_281_600,
        'livemode' => $livemode,
        'data' => ['object' => [
            'id' => 'cs_test_1',
            'object' => 'checkout.session',
            'metadata' => ['order_id' => (string) $order->id],
        ]],
    ];
}

beforeEach(function () {
    Queue::fake();
    config(['services.stripe.webhook_secret' => 'whsec_platform']);
});

describe('FR-028 webhook ingest', function () {
    it('rejects an invalid signature with 400 and stores nothing', function () {
        postStripeEvent('/api/webhooks/stripe', checkoutCompletedEvent(Order::factory()->create()), 'whsec_forged')
            ->assertStatus(400);

        expect(PaymentEvent::query()->count())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('rejects a live-mode event with 400 and stores nothing', function () {
        postStripeEvent('/api/webhooks/stripe', checkoutCompletedEvent(Order::factory()->create(), livemode: true), 'whsec_platform')
            ->assertStatus(400);

        expect(PaymentEvent::query()->count())->toBe(0);
        Queue::assertNothingPushed();
    });

    it('stores a verified event with its snapshot refs, then queues its processing', function () {
        $order = Order::factory()->create();

        postStripeEvent('/api/webhooks/stripe', checkoutCompletedEvent($order), 'whsec_platform')
            ->assertOk()
            ->assertExactJson(['received' => true]);

        $stored = PaymentEvent::query()->sole();
        expect($stored)
            ->stripe_event_id->toBe('evt_test_1')
            ->livemode->toBeFalse()
            ->type->toBe('checkout.session.completed')
            ->object_type->toBe('checkout.session')
            ->object_id->toBe('cs_test_1')
            ->order_id->toBe($order->id)
            ->store_id->toBe($order->store_id)
            ->stripe_created_at->getTimestamp()->toBe(1_765_281_600)
            ->outcome->toBeNull();

        Queue::assertPushed(ProcessPaymentEvent::class, 1);
    });

    it('finds the order by the payment for a refund without our metadata, but never for a session', function () {
        $order = Order::factory()->paid()->create(['stripe_payment_intent_id' => 'pi_test_1']);

        $refundEvent = deliverStripeEvent('refund.created', 'evt_refund', ['id' => 're_1', 'object' => 'refund', 'payment_intent' => 'pi_test_1', 'metadata' => []]);
        $sessionEvent = deliverStripeEvent('checkout.session.completed', 'evt_session', ['id' => 'cs_1', 'object' => 'checkout.session', 'payment_intent' => 'pi_test_1', 'metadata' => []]);

        expect($refundEvent)
            ->order_id->toBe($order->id)
            ->store_id->toBe($order->store_id)
            ->and($sessionEvent->order_id)->toBeNull();
    });

    it('answers a duplicate of a processed event with 200 and queues nothing new', function () {
        $event = checkoutCompletedEvent(Order::factory()->create());

        postStripeEvent('/api/webhooks/stripe', $event, 'whsec_platform')->assertOk();
        PaymentEvent::query()->update(['outcome' => PaymentEventOutcome::Processed, 'processed_at' => now()]);
        postStripeEvent('/api/webhooks/stripe', $event, 'whsec_platform')->assertOk();

        expect(PaymentEvent::query()->count())->toBe(1);
        Queue::assertPushed(ProcessPaymentEvent::class, 1);
    });

    it('queues an unprocessed event again on redelivery, so a failed first dispatch is recovered', function () {
        $event = checkoutCompletedEvent(Order::factory()->create());

        postStripeEvent('/api/webhooks/stripe', $event, 'whsec_platform')->assertOk();
        postStripeEvent('/api/webhooks/stripe', $event, 'whsec_platform')->assertOk();

        $stored = PaymentEvent::query()->sole();
        Queue::assertPushed(ProcessPaymentEvent::class, 2);
        Queue::assertPushed(ProcessPaymentEvent::class, fn (ProcessPaymentEvent $job): bool => $job->paymentEvent->is($stored));
    });
});
