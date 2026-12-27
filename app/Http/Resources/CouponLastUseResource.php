<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The newest order with a coupon of the store (contracts/vendor.md `CouponLastUse`). Load the order
 * with `coupon`, `user` and `Order::itemRelations()`.
 *
 * @mixin Order
 */
class CouponLastUseResource extends JsonResource
{
    public function __construct(Order $order, private readonly CarbonInterface $at)
    {
        parent::__construct($order);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'coupon' => CouponResource::make($this->coupon, $this->at),
            'order_number' => $this->number,
            'placed_at' => $this->created_at->toIso8601String(),
            'customer_name' => PersonalDataMask::name($request->user(), $this->user),
            'discount_cents' => $this->discount_cents,
            'items' => OrderItemResource::collection($this->items),
        ];
    }
}
