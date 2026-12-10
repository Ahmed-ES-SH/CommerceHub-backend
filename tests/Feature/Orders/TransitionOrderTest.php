<?php

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Models\PaymentEvent;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Support\Carbon;

/*
 * Order state machine (FR-029, research R8): legal changes only, one history row per axis change,
 * and the timestamps schema v5 requires.
 */

/**
 * @return list<array{string, ?string, string}> axis, from, to of the order's history, oldest first
 */
function historyOf(Order $order): array
{
    return OrderStatusChange::query()
        ->where('order_id', $order->id)
        ->orderBy('id')
        ->get()
        ->map(fn (OrderStatusChange $change) => [$change->axis->value, $change->from_value, $change->to_value])
        ->all();
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('FR-029 TransitionOrder', function () {
    it('confirms a paid order with one history row per axis, linked to the payment event', function () {
        $order = Order::factory()->pendingPayment()->create();
        $paymentEvent = PaymentEvent::factory()->checkoutCompleted($order)->create();

        app(TransitionOrder::class)->handle(
            $order, new OrderTransition(
                status: OrderStatus::Confirmed,
                paymentStatus: PaymentStatus::Paid,
                actorType: OrderActorType::Stripe,
                paymentEvent: $paymentEvent,
            ));

        expect($order->fresh())
            ->status->toBe(OrderStatus::Confirmed)
            ->payment_status->toBe(PaymentStatus::Paid)
            ->paid_at->toEqual(now())
            ->and(historyOf($order))->toBe([
                ['status', 'pending_payment', 'confirmed'],
                ['payment_status', 'unpaid', 'paid'],
            ])
            ->and(OrderStatusChange::query()->where('order_id', $order->id)->get())
            ->each(fn ($change) => $change
                ->actor_type->toBe(OrderActorType::Stripe)
                ->actor_id->toBeNull()
                ->payment_event_id->toBe($paymentEvent->id));
    });

    it('expires an unpaid order with its reason and expired_at', function () {
        $order = Order::factory()->pendingPayment()->create();

        app(TransitionOrder::class)->handle($order, new OrderTransition(status: OrderStatus::Expired, reason: OrderStatusReason::SessionExpired));

        expect($order->fresh())
            ->status->toBe(OrderStatus::Expired)
            ->expired_at->toEqual(now())
            ->and(OrderStatusChange::query()->sole())
            ->reason->toBe(OrderStatusReason::SessionExpired)
            ->actor_type->toBe(OrderActorType::System);
    });

    it('cancels a paid order for the customer and records who did it', function () {
        $order = Order::factory()->paid()->create();
        $customer = User::query()->findOrFail($order->user_id);

        app(TransitionOrder::class)->handle(
            $order, new OrderTransition(
                status: OrderStatus::Cancelled,
                paymentStatus: PaymentStatus::RefundPending,
                actorType: OrderActorType::Customer,
                actorId: $customer->id,
                reason: OrderStatusReason::CustomerCancelled,
            ));

        expect($order->fresh())
            ->cancelled_at->toEqual(now())
            ->refund_requested_at->toEqual(now())
            ->and(OrderStatusChange::query()->where('order_id', $order->id)->pluck('actor_id')->all())
            ->toBe([$customer->id, $customer->id]);
    });

    it('sets refunded_at when the refund completes', function () {
        $order = Order::factory()->paid()->create();
        app(TransitionOrder::class)->handle($order, new OrderTransition(status: OrderStatus::Cancelled, paymentStatus: PaymentStatus::RefundPending));

        app(TransitionOrder::class)->handle($order, new OrderTransition(paymentStatus: PaymentStatus::Refunded, actorType: OrderActorType::Stripe));

        expect($order->fresh()->refunded_at)->toEqual(now());
    });

    it('moves fulfillment forward one step at a time, stamping shipped_at and delivered_at', function () {
        $order = Order::factory()->paid()->create();

        foreach ([FulfillmentStatus::Processing, FulfillmentStatus::Shipped, FulfillmentStatus::Delivered] as $next) {
            app(TransitionOrder::class)->handle($order, new OrderTransition(fulfillmentStatus: $next, actorType: OrderActorType::Vendor));
        }

        expect($order->fresh())
            ->shipped_at->toEqual(now())
            ->delivered_at->toEqual(now())
            ->and(historyOf($order))->toBe([
                ['fulfillment_status', 'unfulfilled', 'processing'],
                ['fulfillment_status', 'processing', 'shipped'],
                ['fulfillment_status', 'shipped', 'delivered'],
            ]);
    });

    it('rejects an illegal change with ILLEGAL_TRANSITION and changes nothing', function () {
        $order = Order::factory()->pendingPayment()->create();

        $error = null;
        try {
            app(TransitionOrder::class)->handle($order, new OrderTransition(status: OrderStatus::Expired, paymentStatus: PaymentStatus::Refunded));
        } catch (ApiException $exception) {
            $error = $exception;
        }

        expect($error?->errorCode)->toBe(ErrorCode::IllegalTransition)
            ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
            ->and(historyOf($order))->toBe([]);
    });

    it('rejects a fulfillment change on an order that is not confirmed', function () {
        $order = Order::factory()->pendingPayment()->create();

        expect(fn () => app(TransitionOrder::class)->handle($order, new OrderTransition(fulfillmentStatus: FulfillmentStatus::Processing)))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));
    });

    it('writes nothing for an axis that already has the requested value', function () {
        $order = Order::factory()->paid()->create();

        app(TransitionOrder::class)->handle($order, new OrderTransition(status: OrderStatus::Confirmed, paymentStatus: PaymentStatus::Paid));

        expect(historyOf($order))->toBe([]);
    });

    it('never records an actor id for an automated actor', function () {
        $order = Order::factory()->pendingPayment()->create();

        app(TransitionOrder::class)->handle($order, new OrderTransition(status: OrderStatus::Expired, actorType: OrderActorType::System, actorId: User::factory()->create()->id));

        expect(OrderStatusChange::query()->sole()->actor_id)->toBeNull();
    });
});
