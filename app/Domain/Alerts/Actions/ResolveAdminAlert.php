<?php

namespace App\Domain\Alerts\Actions;

use App\Domain\Alerts\Models\AdminAlert;
use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * An admin closes an alert, once (US-ALERT-01 AC4). The condition in the update lets only the first of
 * two admins at the same moment write who, when and the note. Closing a `refund_failed` alert also ends
 * the platform's refund requests for its order (ResolvedRefundAlerts).
 */
class ResolveAdminAlert
{
    /**
     * @throws ApiException ILLEGAL_TRANSITION when the alert is already resolved
     */
    public function handle(AdminAlert $alert, int $adminId, ?string $note): AdminAlert
    {
        $resolvedCount = AdminAlert::query()
            ->whereKey($alert->id)
            ->whereNull('resolved_at')
            ->update(['resolved_at' => now(), 'resolved_by' => $adminId, 'resolution_note' => $note]);

        if ($resolvedCount === 0) {
            throw new ApiException(ErrorCode::IllegalTransition, "Alert {$alert->id} is already resolved.");
        }

        return $alert->refresh();
    }
}
