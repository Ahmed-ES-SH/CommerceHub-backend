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

    it('stamps one time on the order and on every history row of one save', function () {
        $order = Order::factory()->paid()->create();
        // A clock that has moved on by a second at every look.
        $start = now();
        $secondsPassed = 0;
        Carbon::setTestNow(function () use ($start, &$secondsPassed) {
            return $start->copy()->addSeconds($secondsPassed++);
        });

        app(TransitionOrder::class)->handle($order, new OrderTransition(status: OrderStatus::Cancelled, paymentStatus: PaymentStatus::RefundPending));

        $order->refresh();
        expect($order->refund_requested_at)->toEqual($order->cancelled_at)
            ->and(OrderStatusChange::query()->where('order_id', $order->id)->get())
            ->toHaveCount(2)
            ->each(fn ($change) => $change->created_at->toEqual($order->cancelled_at));
    });

    it('never records an actor id for an automated actor', function () {
        $order = Order::factory()->pendingPayment()->create();

        app(TransitionOrder::class)->handle($order, new OrderTransition(status: OrderStatus::Expired, actorType: OrderActorType::System, actorId: User::factory()->create()->id));

        expect(OrderStatusChange::query()->sole()->actor_id)->toBeNull();
    });
});

describe('US5 AC3-4 refundUnacceptedPayment', function () {
    it('ends in refund_pending and records both payment steps with the reason and the event', function (
        OrderStatus $status,
        PaymentStatus $paymentStatus,
        OrderStatusReason $reason,
        OrderStatus $endStatus,
        array $history,
    ) {
        $order = Order::factory()->create(['status' => $status, 'payment_status' => $paymentStatus]);
        $paymentEvent = PaymentEvent::factory()->checkoutCompleted($order)->create();

        app(TransitionOrder::class)->refundUnacceptedPayment($order, $reason, $paymentEvent);

        expect($order->fresh())
            ->status->toBe($endStatus)
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->paid_at->toEqual(now())
            ->refund_requested_at->toEqual(now())
            ->and(historyOf($order))->toBe($history)
            ->and(OrderStatusChange::query()->where('order_id', $order->id)->get())
            ->each(fn ($change) => $change
                ->actor_type->toBe(OrderActorType::Stripe)
                ->reason->toBe($reason)
                ->payment_event_id->toBe($paymentEvent->id));
    })->with([
        'expired and unpaid' => [OrderStatus::Expired, PaymentStatus::Unpaid, OrderStatusReason::OrderNotPayable, OrderStatus::Expired, [
            ['payment_status', 'unpaid', 'paid'],
            ['payment_status', 'paid', 'refund_pending'],
        ]],
        'expired after a failed payment' => [OrderStatus::Expired, PaymentStatus::Failed, OrderStatusReason::OrderNotPayable, OrderStatus::Expired, [
            ['payment_status', 'failed', 'paid'],
            ['payment_status', 'paid', 'refund_pending'],
        ]],
        'pending with a wrong amount' => [OrderStatus::PendingPayment, PaymentStatus::Unpaid, OrderStatusReason::AmountMismatch, OrderStatus::Cancelled, [
            ['status', 'pending_payment', 'cancelled'],
            ['payment_status', 'unpaid', 'paid'],
            ['payment_status', 'paid', 'refund_pending'],
        ]],
    ]);

    it('refuses any other order or reason with ILLEGAL_TRANSITION and changes nothing', function (
        OrderStatus $status,
        PaymentStatus $paymentStatus,
        OrderStatusReason $reason,
    ) {
        $order = Order::factory()->create([
            'status' => $status,
            'payment_status' => $paymentStatus,
            'paid_at' => $paymentStatus === PaymentStatus::Unpaid ? null : now(),
            'refunded_at' => $paymentStatus === PaymentStatus::Refunded ? now() : null,
        ]);
        $before = $order->fresh()->getAttributes();
        $paymentEvent = PaymentEvent::factory()->checkoutCompleted($order)->create();

        expect(fn () => app(TransitionOrder::class)->refundUnacceptedPayment($order, $reason, $paymentEvent))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));

        expect($order->fresh()->getAttributes())->toBe($before)
            ->and(historyOf($order))->toBe([]);
    })->with([
        'confirmed, as a wrong amount' => [OrderStatus::Confirmed, PaymentStatus::Paid, OrderStatusReason::AmountMismatch],
        'confirmed, as not payable' => [OrderStatus::Confirmed, PaymentStatus::Paid, OrderStatusReason::OrderNotPayable],
        'pending, as not payable' => [OrderStatus::PendingPayment, PaymentStatus::Unpaid, OrderStatusReason::OrderNotPayable],
        'expired, as a wrong amount' => [OrderStatus::Expired, PaymentStatus::Unpaid, OrderStatusReason::AmountMismatch],
        'expired, for a reason that refunds nothing' => [OrderStatus::Expired, PaymentStatus::Unpaid, OrderStatusReason::SessionExpired],
        'expired, refund pending' => [OrderStatus::Expired, PaymentStatus::RefundPending, OrderStatusReason::OrderNotPayable],
        'expired, refunded' => [OrderStatus::Expired, PaymentStatus::Refunded, OrderStatusReason::OrderNotPayable],
        'expired, refund failed' => [OrderStatus::Expired, PaymentStatus::RefundFailed, OrderStatusReason::OrderNotPayable],
        'cancelled, refund pending' => [OrderStatus::Cancelled, PaymentStatus::RefundPending, OrderStatusReason::AmountMismatch],
    ]);
});
