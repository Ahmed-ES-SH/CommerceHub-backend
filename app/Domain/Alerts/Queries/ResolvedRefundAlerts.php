<?php

namespace App\Domain\Alerts\Queries;

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use Illuminate\Database\Eloquent\Builder;

/**
 * The `refund_failed` alerts an admin has closed. Closing one says the shopper has been dealt with by
 * hand, so the platform asks Stripe for nothing more for that order, not even if a newer alert about
 * it is open: a second repayment cannot be taken back.
 */
class ResolvedRefundAlerts
{
    /**
     * @return Builder<AdminAlert>
     */
    public function alerts(): Builder
    {
        return AdminAlert::query()
            ->where('type', AdminAlertType::RefundFailed)
            ->whereNotNull('resolved_at');
    }
}
