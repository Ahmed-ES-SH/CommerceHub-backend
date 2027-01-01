<?php

namespace App\Domain\Payments\Queries;

use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Exceptions\PaymentEventNotApplicable;
use App\Domain\Payments\Models\PaymentEvent;

/**
 * The order a Checkout Session event is about, locked until the surrounding transaction ends.
 */
class LockSessionOrder
{
    /**
     * @throws PaymentEventNotApplicable when the order is unknown or the event is about another session
     */
    public function handle(PaymentEvent $paymentEvent): Order
    {
        $order = Order::query()->lockForUpdate()->find($paymentEvent->order_id);

        if ($order === null) {
            throw new PaymentEventNotApplicable(
                'The Checkout Session names no known order.',
                isExpected: $paymentEvent->isMarkedForDemoReset(),
            );
        }

        if (! $order->ownsCheckoutSession($paymentEvent->object_id)) {
            throw new PaymentEventNotApplicable("Order {$order->number}: the event is about another Checkout Session.");
        }

        return $order;
    }

    /**
     * The same for an event that can only end a pending order. A repeat for an order that has already
     * ended or been paid is expected.
     *
     * @throws PaymentEventNotApplicable
     */
    public function pending(PaymentEvent $paymentEvent): Order
    {
        $order = $this->handle($paymentEvent);

        if ($order->status !== OrderStatus::PendingPayment) {
            throw new PaymentEventNotApplicable("Order {$order->number} is no longer pending payment.", isExpected: true);
        }

        return $order;
    }
}
