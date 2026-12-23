<?php

namespace App\Console\Commands;

use App\Domain\Payments\Actions\ResendMissingRefunds;
use App\Domain\Payments\Actions\RetryUnfinishedPaymentEvents;
use Illuminate\Console\Command;

/**
 * The safety net for payment work whose queued job was lost or kept failing (US-CHK-05).
 */
class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Retry unfinished payment events and send missing refund requests again';

    public function handle(RetryUnfinishedPaymentEvents $retryUnfinishedPaymentEvents, ResendMissingRefunds $resendMissingRefunds): int
    {
        $from = now()->subDays(config('commerce.reconcile_max_age_days'));
        $until = now()->subMinutes(config('commerce.reconcile_min_age_minutes'));

        // An error in one is reported and does not stop the other.
        rescue(fn () => $retryUnfinishedPaymentEvents->handle($from, $until));
        rescue(fn () => $resendMissingRefunds->handle($from, $until));

        return self::SUCCESS;
    }
}
