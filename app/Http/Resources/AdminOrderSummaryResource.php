<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;

/**
 * One row of the admin's order list (contracts/admin.md `AdminOrderSummary`). Load the order with
 * `store`, `user` and `Order::itemRelations()`.
 *
 * @mixin Order
 */
class AdminOrderSummaryResource extends OrderResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->orderFields(),
            'paid_at' => $this->paid_at?->toIso8601String(),
            'store' => new AdminOrderStoreResource($this->store),
            'customer_name' => PersonalDataMask::name($request->user(), $this->user),
            'grand_total_cents' => $this->grand_total_cents,
            'item_count' => $this->itemCount(),
            'first_item' => $this->firstItem($request),
        ];
    }
}
