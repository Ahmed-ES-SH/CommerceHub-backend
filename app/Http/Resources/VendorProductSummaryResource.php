<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product in the seller's list (contracts/vendor.md `VendorProductSummary`). Load the product with
 * ListVendorProducts: its query adds the numbers, and `variants` holds the active ones only.
 *
 * @mixin Product
 *
 * @property-read ?int $price_from_cents
 * @property-read ?int $price_to_cents
 * @property-read ?int $compare_at_from_cents
 * @property-read int $on_hand
 * @property-read int $reserved
 * @property-read int $available
 * @property-read int $variants_count
 * @property-read bool $low_stock
 * @property-read bool $sold_out
 */
class VendorProductSummaryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $image = $this->images->first();

        return [
            ...VendorProductResource::productFields($this->resource),
            'price_from_cents' => $this->price_from_cents,
            'price_to_cents' => $this->price_to_cents,
            'compare_at_from_cents' => $this->compare_at_from_cents,
            'on_hand' => $this->on_hand,
            'reserved' => $this->reserved,
            'available' => $this->available,
            'variants_count' => $this->variants_count,
            'low_stock' => $this->low_stock,
            'sold_out' => $this->sold_out,
            'image' => $image === null ? null : ProductImageResource::make($image)->resolve($request),
            'stock_rows' => StockRowResource::collection($this->variants)->resolve($request),
        ];
    }
}
