<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;

/**
 * One of the store's orders in full (contracts/vendor.md `VendorOrder`). The customer's email is not
 * part of it. Load the order with `Order::detailRelations()` and `Order::shareRelations()`.
 *
 * @mixin Order
 */
class VendorOrderResource extends OrderResource
{
    /**
     * @param  array{newer_number: ?string, older_number: ?string}  $neighbours
     */
    public function __construct(Order $order, private readonly array $neighbours)
    {
        parent::__construct($order);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->orderFields(),
            ...$this->fullOrderFields($request),
            'customer_name' => PersonalDataMask::name($request->user(), $this->user),
            ...(new OrderShareResource($this->resource))->toArray($request),
            /** @var string|null */
            'newer_number' => $this->neighbours['newer_number'],
            /** @var string|null */
            'older_number' => $this->neighbours['older_number'],
        ];
    }
}
