<?php

namespace App\Http\Resources;

use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;

/**
 * A row of the admin's alert list (contracts/admin.md `AdminAlertRow`): an `Alert` with its order's
 * money and the store's look. Read the alert through ListAdminAlerts, which loads what this needs.
 *
 * @mixin AdminAlert
 */
class AdminAlertRowResource extends AdminAlertResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        $order = $this->order;

        return [
            ...parent::toArray($request),
            'store' => $this->store === null ? null : new AdminOrderStoreResource($this->store),
            'customer_name' => $order === null ? null : PersonalDataMask::name($viewer, $order->user),
            'amount_cents' => $order === null ? null : AdminOrderPaymentEventResource::paidAmountCents($order),
            'order_total_cents' => $order?->grand_total_cents,
            'late_by_minutes' => $order === null ? null : self::lateByMinutes($order),
            'payment_status' => $order?->payment_status->value,
            'is_refund_stopped' => $this->is_refund_stopped,
            'is_note_hidden' => $this->resolution_note !== null && PersonalDataMask::hidesRealPeople($viewer),
        ];
    }

    /**
     * How long after the order expired its payment was recorded. A paid order never expires, so an
     * order with both times was paid late.
     */
    private static function lateByMinutes(Order $order): ?int
    {
        if ($order->expired_at === null || $order->paid_at === null) {
            return null;
        }

        return max(1, (int) round($order->expired_at->diffInSeconds($order->paid_at) / 60));
    }
}
