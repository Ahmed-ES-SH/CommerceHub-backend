<?php

namespace App\Http\Resources;

use App\Domain\Checkout\Data\StartedCheckout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where to pay a pending order (contracts/customer.md §Checkout and orders).
 *
 * @mixin StartedCheckout
 */
class StartedCheckoutResource extends JsonResource
{
    /**
     * @return array{order_id: int, number: string, checkout_url: string, reserved_until: string, reused: bool}
     */
    public function toArray(Request $request): array
    {
        $order = $this->resource->order;

        return [
            'order_id' => $order->id,
            'number' => $order->number,
            'checkout_url' => $order->checkout_url,
            'reserved_until' => $order->reserved_until->toIso8601String(),
            'reused' => $this->resource->isReused,
        ];
    }
}
