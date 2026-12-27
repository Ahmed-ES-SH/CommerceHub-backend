<?php

namespace App\Http\Resources;

use App\Domain\Checkout\Data\OrderTotals;
use App\Domain\Coupons\Data\CouponExample;
use App\Domain\Coupons\Enums\CouponExampleKind;
use App\Domain\Orders\Models\OrderItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One cart without and with a discount (contracts/vendor.md §The example cart).
 *
 * @mixin CouponExample
 */
class CouponExampleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $example = $this->resource;
        $kind = ['kind' => $example->kind->value];

        return match ($example->kind) {
            CouponExampleKind::Cart => [
                ...$kind,
                'order_number' => $example->orderNumber,
                'items' => $this->items($request),
                'without' => $this->priced($example->without),
                'with' => $this->priced($example->with),
                'shipping' => $this->shipping($example->with),
                'difference_cents' => $example->with->grandTotalCents - $example->without->grandTotalCents,
            ],
            CouponExampleKind::OrderBelowMinimum => [
                ...$kind,
                'order_number' => $example->orderNumber,
                'items' => $this->items($request),
                'subtotal_cents' => $example->subtotalCents,
                'min_subtotal_cents' => $example->minSubtotalCents,
            ],
            CouponExampleKind::NoProducts => $kind,
            CouponExampleKind::BelowMinimum => [...$kind, 'min_subtotal_cents' => $example->minSubtotalCents],
        };
    }

    /**
     * @return Collection<int, array{variant_id: int, product_name: string, variant_label: string, quantity: int, line_total_cents: int, image: array{urls: object, alt_text: ?string}|null}>
     */
    private function items(Request $request): Collection
    {
        return $this->resource->items->toBase()->map(fn (OrderItem $item): array => [
            'variant_id' => $item->variant_id,
            'product_name' => $item->product_name,
            'variant_label' => $item->variant_label,
            'quantity' => $item->quantity,
            'line_total_cents' => $item->line_total_cents,
            'image' => OrderItemResource::photo($item, $request),
        ]);
    }

    /**
     * @return array{totals: array<string, int>, items_after_discount_cents: int, vendor_share_cents: int}
     */
    private function priced(OrderTotals $totals): array
    {
        return [
            'totals' => $totals->amounts(),
            'items_after_discount_cents' => $totals->subtotalCents - $totals->discountCents,
            'vendor_share_cents' => $totals->grandTotalCents - $totals->platformFeeCents,
        ];
    }

    /**
     * `lost` when the discount brings shipping back, otherwise whether it is free with the discount.
     */
    private function shipping(OrderTotals $with): string
    {
        return match (true) {
            $with->lostFreeShipping => 'lost',
            $with->shippingCents === 0 => 'free',
            default => 'charged',
        };
    }
}
