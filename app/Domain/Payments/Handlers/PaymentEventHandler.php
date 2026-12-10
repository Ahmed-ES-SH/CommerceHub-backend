<?php

namespace App\Domain\Payments\Handlers;

use App\Domain\Payments\Exceptions\PaymentEventNotApplicable;
use App\Domain\Payments\Models\PaymentEvent;

/**
 * Applies one Stripe event type to the platform's state. Registered by type in
 * `config('commerce.webhook_handlers')` and run by `ProcessPaymentEvent` inside a transaction.
 * A handler locks the related order with `lockForUpdate()` before it changes it.
 */
interface PaymentEventHandler
{
    /**
     * @throws PaymentEventNotApplicable when the event no longer fits the order's state
     */
    public function handle(PaymentEvent $paymentEvent): void;
}
