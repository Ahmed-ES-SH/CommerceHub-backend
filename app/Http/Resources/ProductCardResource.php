<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductCardResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, price_from_cents: ?int, compare_at_from_cents: ?int, image: array{urls: object}|null, store: array{slug: string, name: string}}
     */
    public function toArray(Request $request): array
    {
        $cheapestVariant = $this->variants->sortBy('price_cents')->first();
        $image = $this->images->first();
        $imageData = $image === null ? null : ProductImageResource::make($image)->resolve($request);

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'price_from_cents' => $cheapestVariant?->price_cents,
            'compare_at_from_cents' => $cheapestVariant?->compare_at_price_cents,
            'image' => $imageData === null ? null : [
                'urls' => $imageData['urls'],
            ],
            'store' => [
                'slug' => $this->store->slug,
                'name' => $this->store->name,
            ],
        ];
    }
}
