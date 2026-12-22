<?php

namespace App\Http\Resources;

use App\Domain\Cart\Data\CartLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CartLine */
class CartLineResource extends JsonResource
{
    /**
     * @return array{variant_id: int, product_name: string, product_slug: string, variant_label: string, quantity: int, unit_price_cents: int, compare_at_price_cents: ?int, available: int, image: array{urls: object}|null}
     */
    public function toArray(Request $request): array
    {
        $variant = $this->resource->variant;
        $image = $variant->product->images->first();

        return [
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'product_slug' => $variant->product->slug,
            'variant_label' => $variant->label(),
            'quantity' => $this->resource->quantity,
            'unit_price_cents' => $variant->price_cents,
            'compare_at_price_cents' => $variant->compare_at_price_cents,
            'available' => $this->resource->available,
            'image' => $image === null ? null : [
                'urls' => ProductImageResource::make($image)->resolve($request)['urls'],
            ],
        ];
    }
}
