<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Models\PaymentEvent;

/**
 * Finishes the events of orders that are about to be deleted, so that a job still waiting for one does
 * nothing and payments:reconcile does not send it again. Runs in the caller's transaction, which holds
 * the orders' locks.
 */
class IgnoreWaitingPaymentEvents
{
    /**
     * @param  list<int>  $orderIds
     */
    public function handle(array $orderIds): void
    {
        PaymentEvent::query()
            ->whereIn('order_id', $orderIds)
            ->unfinished()
            ->update([
                'outcome' => PaymentEventOutcome::Ignored,
                'processed_at' => now(),
                'error' => 'The demo reset deleted its order.',
            ]);
    }
}
