<?php

namespace App\Http\Resources;

use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;

/**
 * A shopper's own order in full (contracts/customer.md §The shopper's answers): a list row and "One
 * order in full". Load the order with `store` and `Order::detailRelations()`.
 *
 * @mixin Order
 */
class OrderDetailResource extends OrderSummaryResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            ...$this->fullOrderFields($request),
        ];
    }
}
