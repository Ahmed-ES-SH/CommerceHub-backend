<?php

namespace App\Domain\Payments\Handlers;

use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\Queries\LockSessionOrder;

/**
 * A delayed payment failed after the shopper finished the payment page (US-CHK-04 AC1): the order
 * expires with a failed payment and its stock is released.
 */
class AsyncPaymentFailed implements PaymentEventHandler
{
    public function __construct(
        private LockSessionOrder $lockSessionOrder,
        private ExpireOrder $expireOrder,
    ) {}

    public function handle(PaymentEvent $paymentEvent): void
    {
        $this->expireOrder->afterPaymentEvent(
            $this->lockSessionOrder->pending($paymentEvent),
            $paymentEvent,
            OrderStatusReason::AsyncPaymentFailed,
            PaymentStatus::Failed,
        );
    }
}
