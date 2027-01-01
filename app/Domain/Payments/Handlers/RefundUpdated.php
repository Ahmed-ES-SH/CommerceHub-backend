<?php

namespace App\Domain\Payments\Handlers;

use App\Domain\Alerts\Actions\RaiseAdminAlert;
use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Exceptions\PaymentEventNotApplicable;
use App\Domain\Payments\Models\PaymentEvent;
use App\Mail\OrderRefundDelayed;
use App\Mail\OrderRefunded;
use Illuminate\Support\Facades\Mail;
use Stripe\Refund;

/**
 * Stripe reported how an order's refund is going (US-ORD-03 AC3). The first refund that counts is saved on
 * the order, and from then on only that one can change it. Writes no ledger entry.
 */
class RefundUpdated implements PaymentEventHandler
{
    public function __construct(
        private TransitionOrder $transitionOrder,
        private RaiseAdminAlert $raiseAdminAlert,
    ) {}

    public function handle(PaymentEvent $paymentEvent): void
    {
        $refund = $paymentEvent->payload['data']['object'];
        $order = $this->lockOrderOf($paymentEvent, $refund);
        $result = $this->resultOf($refund);
        $this->ensureNotLate($order, $result);

        $order->update([
            'stripe_refund_id' => $refund['id'],
            'refund_failure_reason' => $result === PaymentStatus::RefundFailed ? $this->failureReasonOf($refund) : null,
        ]);
        $this->transitionOrder->handle($order, new OrderTransition(
            paymentStatus: $result,
            actorType: OrderActorType::Stripe,
            paymentEvent: $paymentEvent,
        ));

        if ($result === PaymentStatus::RefundFailed) {
            $this->alert($order, $paymentEvent);
        }

        $this->emailShopper($order, $result, $refund);
    }

    /**
     * @param  array<string, mixed>  $refund
     *
     * @throws PaymentEventNotApplicable when the order is unknown or the refund does not count for it
     */
    private function lockOrderOf(PaymentEvent $paymentEvent, array $refund): Order
    {
        $order = Order::query()->lockForUpdate()->find($paymentEvent->order_id);

        if ($order === null) {
            throw new PaymentEventNotApplicable(
                "Refund {$refund['id']} belongs to no known order.",
                isExpected: $paymentEvent->isMarkedForDemoReset(),
            );
        }

        $isForItsPayment = $order->stripe_payment_intent_id !== null
            && $order->stripe_payment_intent_id === $refund['payment_intent'];

        if (! $isForItsPayment || ! $this->countsFor($order, $refund)) {
            throw new PaymentEventNotApplicable("Order {$order->number}: refund {$refund['id']} is not the refund it waits for.");
        }

        return $order;
    }

    /**
     * Stripe repeats events and does not keep their order. After the end only a late failure still changes something.
     *
     * @throws PaymentEventNotApplicable
     */
    private function ensureNotLate(Order $order, PaymentStatus $result): void
    {
        if ($order->payment_status !== PaymentStatus::RefundPending && ! $order->payment_status->canTransitionTo($result)) {
            throw new PaymentEventNotApplicable(
                "Order {$order->number}: its refund already ended as {$order->payment_status->value}.",
                isExpected: true,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $refund
     */
    private function countsFor(Order $order, array $refund): bool
    {
        if ($order->stripe_refund_id !== null) {
            return $order->stripe_refund_id === $refund['id'];
        }

        return $order->payment_status === PaymentStatus::RefundPending
            && ($this->isRequestedByUs($order, $refund) || $this->isWorkingFullRefund($order, $refund));
    }

    /**
     * RefundOrder names the order in the refund's metadata.
     *
     * @param  array<string, mixed>  $refund
     */
    private function isRequestedByUs(Order $order, array $refund): bool
    {
        return (string) ($refund['metadata']['order_id'] ?? '') === (string) $order->id;
    }

    /**
     * A refund made by hand in Stripe that gives everything back. One that already failed does not count,
     * because our own request can still work. The paid amount comes from the payment itself: an order that
     * was paid a wrong amount has another total.
     *
     * @param  array<string, mixed>  $refund
     */
    private function isWorkingFullRefund(Order $order, array $refund): bool
    {
        $payment = $order->statusChanges()
            ->with('paymentEvent')
            ->where('axis', OrderStatusAxis::PaymentStatus)
            ->where('to_value', PaymentStatus::Paid)
            ->first();
        $paidSession = $payment?->paymentEvent?->payload['data']['object'] ?? null;

        return $paidSession !== null
            && $refund['amount'] === $paidSession['amount_total']
            && $refund['currency'] === $paidSession['currency']
            && $this->resultOf($refund) !== PaymentStatus::RefundFailed;
    }

    /**
     * @param  array<string, mixed>  $refund
     *
     * @throws PaymentEventNotApplicable for a status that stripe-php does not document
     */
    private function resultOf(array $refund): PaymentStatus
    {
        return match ($refund['status']) {
            Refund::STATUS_PENDING, Refund::STATUS_REQUIRES_ACTION => PaymentStatus::RefundPending,
            Refund::STATUS_SUCCEEDED => PaymentStatus::Refunded,
            Refund::STATUS_FAILED, Refund::STATUS_CANCELED => PaymentStatus::RefundFailed,
            default => throw new PaymentEventNotApplicable("Refund {$refund['id']} has an unknown status."),
        };
    }

    /**
     * Stripe may give no reason, above all for a canceled refund; its status says enough then.
     *
     * @param  array<string, mixed>  $refund
     */
    private function failureReasonOf(array $refund): string
    {
        return $refund['failure_reason'] ?? $refund['status'];
    }

    /**
     * Only an end that the payment has just reached gets this far: ensureNotLate() has refused a repeat of
     * it. A refund that is still on its way is not news. The amount is the refund's, never the order's total.
     *
     * @param  array<string, mixed>  $refund
     */
    private function emailShopper(Order $order, PaymentStatus $result, array $refund): void
    {
        $email = match ($result) {
            PaymentStatus::Refunded => new OrderRefunded($order, $refund['amount'], $refund['currency']),
            PaymentStatus::RefundFailed => new OrderRefundDelayed($order, $refund['amount'], $refund['currency']),
            default => null,
        };

        if ($email !== null) {
            Mail::to($order->user)->queue($email);
        }
    }

    private function alert(Order $order, PaymentEvent $paymentEvent): void
    {
        $this->raiseAdminAlert->handle(
            AdminAlertType::RefundFailed,
            "Order {$order->number}: its refund failed ({$order->refund_failure_reason}). The shopper has to be repaid outside the platform.",
            order: $order,
            paymentEvent: $paymentEvent,
        );
    }
}
