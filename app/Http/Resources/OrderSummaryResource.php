<?php

namespace App\Http\Resources;

use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;

/**
 * One row of the shopper's order list (contracts/customer.md §The shopper's answers). Load the order
 * with `store` and `Order::itemRelations()`.
 *
 * @mixin Order
 */
class OrderSummaryResource extends OrderResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->orderFields(),
            'store' => new OrderStoreResource($this->store),
            'grand_total_cents' => $this->grand_total_cents,
            'items' => OrderItemResource::collection($this->items),
            'reserved_until' => $this->reserved_until?->toIso8601String(),
            'checkout_url' => $this->payableCheckoutUrl(),
        ];
    }
}
