<?php

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Support\Facades\Log;

/*
 * Stripe reports that an order will not be paid (US-CHK-04 AC1, FR-030). The events arrive through
 * the signed webhook, so these tests also cover how an event finds its order and session.
 */

/**
 * @param  array<string, mixed>  $sessionChanges  overrides of the Checkout Session in the payload
 */
function deliverSessionEvent(Order $order, string $type, string $eventId = 'evt_1', array $sessionChanges = []): PaymentEvent
{
    config(['services.stripe.webhook_secret' => 'whsec_platform']);
    $payload = json_encode([
        'id' => $eventId,
        'object' => 'event',
        'type' => $type,
        'created' => now()->timestamp,
        'livemode' => false,
        'data' => ['object' => [
            'id' => $order->stripe_checkout_session_id,
            'object' => 'checkout.session',
            'payment_status' => 'unpaid',
            'metadata' => ['order_id' => (string) $order->id],
            ...$sessionChanges,
        ]],
    ]);

    test()->call('POST', '/api/webhooks/stripe', server: [
        'HTTP_STRIPE_SIGNATURE' => stripeSignature($payload, 'whsec_platform'),
        'CONTENT_TYPE' => 'application/json',
    ], content: $payload)->assertOk();

    return PaymentEvent::query()->where('stripe_event_id', $eventId)->sole();
}

dataset('unpaid endings', ['checkout.session.expired', 'checkout.session.async_payment_failed']);

describe('US5 AC1 FR-030 unpaid endings', function () {
    it('expires the order, releases its stock and links the event', function (string $type, PaymentStatus $paymentStatus, array $history) {
        $order = reservedOrder();

        $event = deliverSessionEvent($order, $type);

        expect($event->outcome)->toBe(PaymentEventOutcome::Processed);
        expect($order->fresh())
            ->status->toBe(OrderStatus::Expired)
            ->payment_status->toBe($paymentStatus)
            ->expired_at->not->toBeNull();
        expect(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(5)->reserved->toBe(0);

        $changes = OrderStatusChange::query()->where('order_id', $order->id)->orderBy('id')->get();
        expect($changes->map(fn (OrderStatusChange $change): array => [$change->from_value, $change->to_value, $change->reason])->all())->toBe($history);
        expect($changes)->each(fn ($change) => $change->actor_type->toBe(OrderActorType::Stripe)->payment_event_id->toBe($event->id));
    })->with([
        'time ran out' => ['checkout.session.expired', PaymentStatus::Unpaid, [
            ['pending_payment', 'expired', OrderStatusReason::SessionExpired],
        ]],
        'payment failed' => ['checkout.session.async_payment_failed', PaymentStatus::Failed, [
            ['pending_payment', 'expired', OrderStatusReason::AsyncPaymentFailed],
            ['unpaid', 'failed', OrderStatusReason::AsyncPaymentFailed],
        ]],
    ]);

    it('changes nothing for a repeat and logs it only as info', function (string $type) {
        $order = reservedOrder();
        deliverSessionEvent($order, $type, 'evt_1');
        $ended = $order->fresh()->getAttributes();
        Log::spy();

        deliverSessionEvent($order, $type, 'evt_1');
        $repeat = deliverSessionEvent($order, $type, 'evt_2');

        expect($repeat->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->getAttributes())->toBe($ended)
            ->and(InventoryMovement::query()->where('type', InventoryMovementType::Release)->count())->toBe(1);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $repeat->id);
        Log::shouldNotHaveReceived('error');
    })->with('unpaid endings');

    it('leaves a confirmed order alone', function (string $type) {
        $order = reservedOrder();
        ProcessPaymentEvent::dispatchSync(PaymentEvent::factory()->checkoutCompleted($order)->create());
        $confirmed = $order->fresh()->getAttributes();
        Log::spy();

        $event = deliverSessionEvent($order, $type);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->getAttributes())->toBe($confirmed)
            ->and(InventoryMovement::query()->where('type', InventoryMovementType::Release)->count())->toBe(0);
        Log::shouldNotHaveReceived('error');
    })->with('unpaid endings');
});

describe('events that are not about the order\'s own session', function () {
    it('are ignored and logged as an error', function (?string $ownSessionId, string $type) {
        $order = reservedOrder(['stripe_checkout_session_id' => $ownSessionId]);
        Log::spy();

        $event = deliverSessionEvent($order, $type, sessionChanges: ['id' => 'cs_other']);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
            ->and(ProductVariant::query()->find($order->items()->value('variant_id'))->reserved)->toBe(2);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $event->id);
    })->with([
        'another session' => ['cs_own'],
        'no session saved for the order' => [null],
    ])->with('unpaid endings');

    it('are ignored and logged as an error when the order is unknown', function () {
        $order = reservedOrder();
        Log::spy();

        $event = deliverSessionEvent($order, 'checkout.session.expired', sessionChanges: ['metadata' => []]);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $event->id);
    });
});
