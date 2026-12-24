<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;

/**
 * One row of the seller's order list (contracts/vendor.md §Order list). Load the order with `user`
 * and `Order::itemRelations()`.
 *
 * @mixin Order
 */
class VendorOrderSummaryResource extends OrderResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->orderFields(),
            'customer_name' => PersonalDataMask::name($request->user(), $this->user),
            /** @var string */
            'ship_city' => $this->shipping_address['city'], // The city is never hidden.
            'grand_total_cents' => $this->grand_total_cents,
            'item_count' => $this->itemCount(),
            'first_item' => $this->firstItem($request),
        ];
    }
}
