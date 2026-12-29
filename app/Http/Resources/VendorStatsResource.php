<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Reporting\Data\VendorFigures;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The numbers of the seller's Overview (contracts/vendor.md `VendorStats`).
 *
 * @mixin VendorFigures
 */
class VendorStatsResource extends JsonResource
{
    /**
     * @return array{revenue_cents: int, best_sellers: list<array{product_id: int, name: string, image: ?array<string, mixed>, units_sold: int}>, low_stock: list<array{product_id: int, name: string, image: ?array<string, mixed>, variant_label: ?string, available: int}>}
     */
    public function toArray(Request $request): array
    {
        return [
            'revenue_cents' => $this->resource->revenueCents,
            'best_sellers' => $this->resource->bestSellers->map(fn (Product $product): array => [
                'product_id' => $product->id,
                'name' => $product->name,
                'image' => $this->firstImage($product, $request),
                'units_sold' => $product->units_sold,
            ])->all(),
            'low_stock' => $this->resource->lowStock->map(fn (ProductVariant $variant): array => [
                'product_id' => $variant->product_id,
                'name' => $variant->product->name,
                'image' => $this->firstImage($variant->product, $request),
                'variant_label' => $variant->variants_count === 1 ? null : $variant->label(),
                'available' => $variant->available(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function firstImage(Product $product, Request $request): ?array
    {
        $image = $product->images->first();

        return $image === null ? null : ProductImageResource::make($image)->resolve($request);
    }
}
