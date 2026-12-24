<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The parts that the order answers of the shopper, the seller and the admin are built from
 * (contracts/customer.md §Order shapes).
 *
 * @mixin Order
 */
abstract class OrderResource extends JsonResource
{
    /**
     * "The order": sent in every answer, rows of a list too.
     *
     * @return array{number: string, created_at: string, status: string, payment_status: string, fulfillment_status: string}
     */
    protected function orderFields(): array
    {
        return [
            'number' => $this->number,
            'created_at' => $this->created_at->toIso8601String(),
            'status' => $this->status->value,
            'payment_status' => $this->payment_status->value,
            'fulfillment_status' => $this->fulfillment_status->value,
        ];
    }

    /**
     * "One order in full". Load the order with `Order::detailRelations()`.
     *
     * @return array<string, mixed>
     */
    protected function fullOrderFields(Request $request): array
    {
        return [
            'subtotal_cents' => $this->subtotal_cents,
            'discount_cents' => $this->discount_cents,
            'shipping_cents' => $this->shipping_cents,
            'tax_cents' => $this->tax_cents,
            'grand_total_cents' => $this->grand_total_cents,
            'coupon_code' => $this->coupon_code,
            'paid_at' => $this->paid_at?->toIso8601String(),
            'refunded_at' => $this->refunded_at?->toIso8601String(),
            'shipped_at' => $this->shipped_at?->toIso8601String(),
            'delivered_at' => $this->delivered_at?->toIso8601String(),
            'items' => OrderItemResource::collection($this->items),
            'shipping_address' => $this->shippingAddress($request),
            'history' => $this->history(),
        ];
    }

    /**
     * The history entries. The admin's say more, so the admin's order replaces this.
     */
    protected function history(): AnonymousResourceCollection
    {
        return OrderStatusChangeResource::history($this->statusChanges);
    }

    /**
     * The units ordered. Load the order with `Order::itemRelations()`.
     */
    protected function itemCount(): int
    {
        return (int) $this->items->sum('quantity');
    }

    /**
     * The first line, as a list shows it. Load the order with `Order::itemRelations()`.
     *
     * @return array{product_name: string, image: array{urls: object, alt_text: ?string}|null}
     */
    protected function firstItem(Request $request): array
    {
        $item = $this->items->first();

        return [
            'product_name' => $item->product_name,
            'image' => OrderItemResource::photo($item, $request),
        ];
    }

    /**
     * @return array{recipient_name: string, line1: ?string, line2: ?string, city: string, state: ?string, postal_code: ?string, country: string, phone: ?string}
     */
    private function shippingAddress(Request $request): array
    {
        $address = PersonalDataMask::shippingAddress($request->user(), $this->user, $this->shipping_address);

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
