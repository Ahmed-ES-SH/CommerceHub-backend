<?php

namespace App\Domain\Payments\Handlers;

use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\Queries\LockSessionOrder;
use App\Domain\Stores\Enums\StoreStatus;

/**
 * The payment page expired, because the time to pay ran out (US-CHK-04 AC1) or a suspension closed
 * it (US-STORE-04): the order expires and its stock is released.
 */
class CheckoutSessionExpired implements PaymentEventHandler
{
    public function __construct(
        private LockSessionOrder $lockSessionOrder,
        private ExpireOrder $expireOrder,
    ) {}

    public function handle(PaymentEvent $paymentEvent): void
    {
        $order = $this->lockSessionOrder->pending($paymentEvent);

        $this->expireOrder->afterPaymentEvent($order, $paymentEvent, $this->endingReason($order));
    }

    /**
     * Stripe may report a page that a suspension closed before the suspension's own job ends the
     * order. The store is read without a lock, as only the recorded reason depends on it.
     */
    private function endingReason(Order $order): OrderStatusReason
    {
        return $order->store()->where('status', StoreStatus::Suspended)->exists()
            ? OrderStatusReason::StoreSuspended
            : OrderStatusReason::SessionExpired;
    }
}
