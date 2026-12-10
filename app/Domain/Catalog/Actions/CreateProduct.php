<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Creates a product with all its variants in one transaction, so a product never exists without a
 * variant (US-CAT-01, data-model.md `ProductVariant`).
 */
class CreateProduct
{
    public function __construct(private AddVariant $addVariant) {}

    /** @param array{name: string, slug?: string, description?: ?string, category_id: int, status: string, variants: list<array{sku: string, attributes: array<string, string|int|float>, price_cents: int, compare_at_price_cents?: ?int, on_hand: int, position?: int}>} $attributes */
    public function handle(Store $store, array $attributes, User $vendor): Product
    {
        $product = DB::transaction(function () use ($store, $attributes, $vendor): Product {
            $product = $store->products()->create([
                'name' => $attributes['name'],
                'slug' => $attributes['slug'] ?? $this->availableSlug($store, $attributes['name']),
                'description' => $attributes['description'] ?? null,
                'category_id' => $attributes['category_id'],
                'status' => ProductStatus::from($attributes['status']),
                'featured_status' => FeaturedStatus::None,
            ]);

            foreach ($attributes['variants'] as $variantAttributes) {
                $this->addVariant->createWithInitialStock($product, $store, $vendor, $variantAttributes);
            }

            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));

            return $product;
        });

        return $product->load(['variants', 'images']);
    }

    /**
     * A slug from the name, suffixed until it is free in the store. Names without any ASCII letter
     * or digit (emoji, symbols) slug to an empty string, so they fall back to a random token.
     */
    private function availableSlug(Store $store, string $name): string
    {
        $baseSlug = Str::slug($name);
        if ($baseSlug === '') {
            $baseSlug = 'product-'.Str::lower(Str::random(8));
        }

        $slug = $baseSlug;
        $suffix = 2;

        while ($store->products()->where('slug', $slug)->exists()) {
            $slug = $baseSlug.'-'.$suffix++;
        }

        return $slug;
    }
}
