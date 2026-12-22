<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A shopper's own order (contracts/customer.md §Checkout and orders).
 *
 * @mixin Order
 */
class OrderDetailResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'store' => [
                'id' => $this->store->id,
                'slug' => $this->store->slug,
                'name' => $this->store->name,
                'theme' => (object) $this->store->theme,
            ],
            'created_at' => $this->created_at->toIso8601String(),
            'status' => $this->status->value,
            'payment_status' => $this->payment_status->value,
            'fulfillment_status' => $this->fulfillment_status->value,
            'subtotal_cents' => $this->subtotal_cents,
            'discount_cents' => $this->discount_cents,
            'shipping_cents' => $this->shipping_cents,
            'tax_cents' => $this->tax_cents,
            'grand_total_cents' => $this->grand_total_cents,
            'coupon_code' => $this->coupon_code,
            'items' => OrderItemResource::collection($this->items),
            'shipping_address' => $this->shippingAddress($request),
            'history' => OrderStatusChangeResource::collection($this->statusChanges),
            'reserved_until' => $this->reserved_until?->toIso8601String(),
            'checkout_url' => $this->payableCheckoutUrl(),
        ];
    }

    /**
     * @return array{recipient_name: string, line1: ?string, line2: ?string, city: string, state: ?string, postal_code: ?string, country: string, phone: ?string}
     */
    private function shippingAddress(Request $request): array
    {
        $address = PersonalDataMask::ownShippingAddress($request->user(), $this->shipping_address);

        return [
            'recipient_name' => $address['recipient_name'],
            'line1' => $address['line1'] ?? null,
            'line2' => $address['line2'] ?? null,
            'city' => $address['city'],
            'state' => $address['state'] ?? null,
            'postal_code' => $address['postal_code'] ?? null,
            'country' => $address['country'],
            'phone' => $address['phone'] ?? null,
        ];
    }
}
