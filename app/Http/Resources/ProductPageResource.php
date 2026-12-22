<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductPageResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, description: ?string, category: array{id: int, slug: string, name: string, name_ar: string}|null, images: array<int, array{id: int, urls: object, width: int, height: int, alt_text: ?string, sort_order: int}>, variants: array<int, array{id: int, sku: string, attributes: object, price_cents: int, compare_at_price_cents: ?int, position: int}>, store: array{id: int, slug: string, name: string, description: ?string, logo: array{urls: object}|null, initials: string, theme: object, product_count?: int}}
     */
    public function toArray(Request $request): array
    {
        $category = $this->resource->relationLoaded('category') ? $this->category : null;

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'category' => $category === null ? null : [
                'id' => $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
                'name_ar' => $category->name_ar,
            ],
            'images' => $this->images->map(function (ProductImage $image) use ($request): array {
                $imageData = ProductImageResource::make($image)->resolve($request);

                return [
                    'id' => $image->id,
                    'urls' => $imageData['urls'],
                    'width' => $imageData['width'],
                    'height' => $imageData['height'],
                    'alt_text' => $image->alt_text,
                    'sort_order' => $image->sort_order,
                ];
            })->values()->all(),
            'variants' => $this->variants->map(fn (ProductVariant $variant): array => [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'attributes' => (object) $variant->attributes,
                'price_cents' => $variant->price_cents,
                'compare_at_price_cents' => $variant->compare_at_price_cents,
                'position' => $variant->position,
            ])->values()->all(),
            'store' => StoreCardResource::make($this->store)->resolve($request),
        ];
    }
}
