<?php

namespace App\Http\Resources;

use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Demo\Support\PersonalDataMask;
use Illuminate\Http\Request;

/**
 * The order of an open `refund_failed` alert, as the admin's order list points to it
 * (contracts/admin.md `meta.oldest_failed_refund`). Load the alert with `order.store`, `order.user`,
 * `order.statusChanges.paymentEvent` and the order's `Order::itemRelations()`.
 */
class AdminOrderFailedRefundResource extends OrderResource
{
    public function __construct(private readonly AdminAlert $alert)
    {
        parent::__construct($alert->order);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'order_number' => $this->number,
            'payment_status' => $this->payment_status->value,
            'customer_name' => PersonalDataMask::name($request->user(), $this->user),
            'amount_cents' => AdminOrderPaymentEventResource::paidAmountCents($this->resource),
            'alerted_at' => $this->alert->created_at->toIso8601String(),
            'store' => new AdminOrderStoreResource($this->store),
            'first_item' => $this->firstItem($request),
        ];
    }
}
