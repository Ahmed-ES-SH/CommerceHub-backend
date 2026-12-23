<?php

namespace App\Domain\Payments\Handlers;

use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\Queries\LockSessionOrder;

/**
 * The time to pay ran out (US-CHK-04 AC1): the order expires and its stock is released.
 */
class CheckoutSessionExpired implements PaymentEventHandler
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
            OrderStatusReason::SessionExpired,
        );
    }
}
