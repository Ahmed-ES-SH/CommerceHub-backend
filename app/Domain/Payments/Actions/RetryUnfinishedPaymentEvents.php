<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Queues events again that never finished: their job was lost, or every try failed. The order's state does not
 * matter here, because the handlers check it.
 */
class RetryUnfinishedPaymentEvents
{
    /**
     * Looks at the events received between the two times, both included.
     */
    public function handle(CarbonInterface $from, CarbonInterface $until): void
    {
        $unfinishedEvents = PaymentEvent::query()
            ->select('id')
            ->where(fn (Builder $query) => $query->whereNull('outcome')->orWhere('outcome', PaymentEventOutcome::Failed))
            ->whereBetween('received_at', [$from, $until])
            ->lazyById();

        foreach ($unfinishedEvents as $paymentEvent) {
            // One failure is reported and does not stop the rest.
            rescue(function () use ($paymentEvent): void {
                ProcessPaymentEvent::dispatch($paymentEvent);
            });
        }
    }
}
