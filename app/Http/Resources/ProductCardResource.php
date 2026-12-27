<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Product */
class ProductCardResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, price_from_cents: ?int, compare_at_from_cents: ?int, image: array{urls: object, width: int, height: int, alt_text: ?string}|null, store: array{slug: string, name: string, theme: object}, default_variant_id: ?int, has_options: bool}
     */
    public function toArray(Request $request): array
    {
        $cheapestVariant = $this->variants->sortBy('price_cents')->first();
        $defaultVariant = $this->variants->first(fn (ProductVariant $variant): bool => $variant->available() > 0);

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'price_from_cents' => $cheapestVariant?->price_cents,
            'compare_at_from_cents' => $cheapestVariant?->compare_at_price_cents,
            'image' => self::image($this->images->first(), $request),
            'store' => [
                'slug' => $this->store->slug,
                'name' => $this->store->name,
                'theme' => (object) $this->store->theme,
            ],
            'default_variant_id' => $defaultVariant?->id,
            'has_options' => $this->variants->count() > 1,
        ];
    }

    /**
     * The photo of a product as a card shows it.
     *
     * @return array{urls: object, width: int, height: int, alt_text: ?string}|null
     */
    public static function image(?ProductImage $image, Request $request): ?array
    {
        if ($image === null) {
            return null;
        }

        $photo = ProductImageResource::make($image)->resolve($request);

        return [
            'urls' => $photo['urls'],
            'width' => $photo['width'],
            'height' => $photo['height'],
            'alt_text' => $photo['alt_text'],
        ];
    }
}
