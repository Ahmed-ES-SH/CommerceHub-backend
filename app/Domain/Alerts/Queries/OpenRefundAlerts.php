<?php

namespace App\Domain\Alerts\Queries;

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use Illuminate\Database\Eloquent\Builder;

/**
 * The `refund_failed` alerts nobody has closed yet. The admin's order list and alert list both point to
 * the longest waiting one, so they read it here and can't disagree.
 */
class OpenRefundAlerts
{
    /**
     * Longest waiting first; the id breaks ties.
     *
     * @return Builder<AdminAlert>
     */
    public function oldestFirst(): Builder
    {
        return AdminAlert::query()
            ->where('type', AdminAlertType::RefundFailed)
            ->whereNull('resolved_at')
            ->oldest()
            ->orderBy('id');
    }
}
