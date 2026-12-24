<?php

namespace App\Domain\Orders\Actions;

use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Models\PaymentEvent;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * The only way an order's status axes change (FR-029, research R8). Locks the order, checks each
 * requested change against its state machine, sets the timestamps schema v5 needs, and writes one
 * `order_status_history` row per step, all in one transaction. An axis already at
 * the requested value is left alone. Everything one save writes carries the same time.
 */
class TransitionOrder
{
    /**
     * Timestamp column stamped when an axis reaches a value.
     *
     * @var array<string, string>
     */
    private const array TimestampFor = [
        'status:expired' => 'expired_at',
        'status:cancelled' => 'cancelled_at',
        'payment_status:paid' => 'paid_at',
        'payment_status:refund_pending' => 'refund_requested_at',
        'payment_status:refunded' => 'refunded_at',
        'fulfillment_status:shipped' => 'shipped_at',
        'fulfillment_status:delivered' => 'delivered_at',
    ];

    /**
     * @throws ApiException ILLEGAL_TRANSITION
     */
    public function handle(Order $order, OrderTransition $transition): Order
    {
        return $this->applyUnderLock($order, $transition, fn (Order $locked): array => $this->changesFor($locked, $transition));
    }

    /**
     * Records a payment that cannot be accepted and starts its refund (US-CHK-05). A pending order with
     * a wrong amount is cancelled; an expired order stays expired. Both payment steps are saved in one
     * update, because the database refuses these orders as `paid` even for a moment.
     *
     * @param  OrderStatusReason  $reason  AmountMismatch for a pending order, OrderNotPayable for an expired one
     *
     * @throws ApiException ILLEGAL_TRANSITION for any other order or reason
     */
    public function refundUnacceptedPayment(Order $order, OrderStatusReason $reason, PaymentEvent $paymentEvent): Order
    {
        $transition = new OrderTransition(actorType: OrderActorType::Stripe, reason: $reason, paymentEvent: $paymentEvent);

        return $this->applyUnderLock($order, $transition, fn (Order $locked): array => $this->unacceptedPaymentChanges($locked, $reason));
    }

    /**
     * @param  Closure(Order): list<array{OrderStatusAxis, OrderStatus|PaymentStatus|FulfillmentStatus, OrderStatus|PaymentStatus|FulfillmentStatus}>  $changesFor
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function applyUnderLock(Order $order, OrderTransition $transition, Closure $changesFor): Order
    {
        DB::transaction(function () use ($order, $transition, $changesFor) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $changes = $changesFor($locked);

            if ($changes === []) {
                return;
            }

            $savedAt = now();
            $this->apply($locked, $changes, $savedAt);
            $this->recordHistory($locked, $changes, $transition, $savedAt);
        });

        return $order->refresh();
    }

    /**
     * @return list<array{OrderStatusAxis, OrderStatus|PaymentStatus|FulfillmentStatus, OrderStatus|PaymentStatus|FulfillmentStatus}>
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function changesFor(Order $order, OrderTransition $transition): array
    {
        return array_values(array_filter([
            $this->change($order, OrderStatusAxis::Status, $order->status, $transition->status),
            $this->change($order, OrderStatusAxis::PaymentStatus, $order->payment_status, $transition->paymentStatus),
            $this->change($order, OrderStatusAxis::FulfillmentStatus, $order->fulfillment_status, $transition->fulfillmentStatus),
        ]));
    }

    /**
     * @return list<array{OrderStatusAxis, OrderStatus|PaymentStatus|FulfillmentStatus, OrderStatus|PaymentStatus|FulfillmentStatus}>
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function unacceptedPaymentChanges(Order $order, OrderStatusReason $reason): array
    {
        $endStatus = match ([$order->status, $reason]) {
            [OrderStatus::PendingPayment, OrderStatusReason::AmountMismatch] => OrderStatus::Cancelled,
            [OrderStatus::Expired, OrderStatusReason::OrderNotPayable] => OrderStatus::Expired,
            default => throw $this->illegal($order, "a payment for a {$order->status->value} order cannot be refunded as {$reason->value}"),
        };

        return array_values(array_filter([
            $this->change($order, OrderStatusAxis::Status, $order->status, $endStatus),
            $this->change($order, OrderStatusAxis::PaymentStatus, $order->payment_status, PaymentStatus::Paid),
            $this->change($order, OrderStatusAxis::PaymentStatus, PaymentStatus::Paid, PaymentStatus::RefundPending),
        ]));
    }

    /**
     * @return array{OrderStatusAxis, OrderStatus|PaymentStatus|FulfillmentStatus, OrderStatus|PaymentStatus|FulfillmentStatus}|null
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function change(
        Order $order,
        OrderStatusAxis $axis,
        OrderStatus|PaymentStatus|FulfillmentStatus $from,
        OrderStatus|PaymentStatus|FulfillmentStatus|null $to,
    ): ?array {
        if ($to === null || $to === $from) {
            return null;
        }

        if (! $from->canTransitionTo($to)) {
            throw $this->illegal($order, "{$axis->value} cannot move from {$from->value} to {$to->value}");
        }

        return [$axis, $from, $to];
    }

    /**
     * @param  list<array{OrderStatusAxis, mixed, OrderStatus|PaymentStatus|FulfillmentStatus}>  $changes
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function apply(Order $order, array $changes, CarbonInterface $savedAt): void
    {
        foreach ($changes as [$axis, , $to]) {
            $order->{$axis->value} = $to;
            $timestampColumn = self::TimestampFor["{$axis->value}:{$to->value}"] ?? null;

            if ($timestampColumn !== null) {
                $order->{$timestampColumn} = $savedAt;
            }
        }

        $this->guardFulfillment($order, $changes);
        $order->save();
    }

    /**
     * Fulfillment moves only on a confirmed order (spec §10.1).
     *
     * @param  list<array{OrderStatusAxis, mixed, mixed}>  $changes
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function guardFulfillment(Order $order, array $changes): void
    {
        $isFulfillmentChanging = in_array(OrderStatusAxis::FulfillmentStatus, array_column($changes, 0), true);

        if ($isFulfillmentChanging && $order->status !== OrderStatus::Confirmed) {
            throw $this->illegal($order, 'fulfillment can only change on a confirmed order');
        }
    }

    /**
     * @param  list<array{OrderStatusAxis, OrderStatus|PaymentStatus|FulfillmentStatus, OrderStatus|PaymentStatus|FulfillmentStatus}>  $changes
     */
    private function recordHistory(Order $order, array $changes, OrderTransition $transition, CarbonInterface $savedAt): void
    {
        foreach ($changes as [$axis, $from, $to]) {
            // Forced because `created_at` is not fillable.
            OrderStatusChange::query()->forceCreate([
                'order_id' => $order->id,
                'axis' => $axis,
                'from_value' => $from->value,
                'to_value' => $to->value,
                'actor_type' => $transition->actorType,
                'actor_id' => $transition->actorType->isAutomated() ? null : $transition->actorId,
                'reason' => $transition->reason,
                'payment_event_id' => $transition->paymentEvent?->id,
                'metadata' => $transition->metadata,
                'created_at' => $savedAt,
            ]);
        }
    }

    private function illegal(Order $order, string $reason): ApiException
    {
        return new ApiException(ErrorCode::IllegalTransition, "Order {$order->number}: {$reason}.");
    }
}
