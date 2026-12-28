<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A product as the platform admin sees it for the home page (contracts/admin.md
 * `AdminFeaturedProduct`). Load it with the `withAdminFeaturedRelations` scope: `variants` then
 * holds the active ones only.
 *
 * @mixin Product
 */
class AdminFeaturedProductResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, description: ?string, status: string, featured_status: string, featured_nominated_at: ?string, featured_at: ?string, price_from_cents: ?int, has_price_range: bool, available: int, category: array{id: int, slug: string, name: string, name_ar: string}, image: array{urls: object, width: int, height: int, alt_text: ?string}|null, store: array{id: int, slug: string, name: string, theme: object, logo: array{urls: object}|null, initials: string, status: string}}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status->value,
            'featured_status' => $this->featured_status->value,
            'featured_nominated_at' => $this->featured_nominated_at?->toIso8601String(),
            'featured_at' => $this->featured_at?->toIso8601String(),
            'price_from_cents' => $this->variants->min('price_cents'),
            'has_price_range' => $this->variants->unique('price_cents')->count() > 1,
            'available' => $this->variants->sum(fn (ProductVariant $variant): int => $variant->available()),
            'category' => $this->category->only(['id', 'slug', 'name', 'name_ar']),
            'image' => ProductCardResource::image($this->images->first(), $request),
            'store' => [
                ...AdminOrderStoreResource::make($this->store)->resolve($request),
                'status' => $this->store->status->value,
            ],
        ];
    }
}
