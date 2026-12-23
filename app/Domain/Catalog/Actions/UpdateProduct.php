<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateProduct
{
    /** @param array{name?: string, slug?: string, description?: ?string, category_id?: int, status?: string} $attributes */
    public function handle(Product $product, Store $store, array $attributes): Product
    {
        $updatedProduct = DB::transaction(function () use ($product, $store, $attributes): Product {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $status = isset($attributes['status'])
                ? ProductStatus::from($attributes['status'])
                : $lockedProduct->status;

            if (isset($attributes['status']) && $status === ProductStatus::Active
                && ! $lockedProduct->variants()->where('status', VariantStatus::Active)->exists()) {
                throw ValidationException::withMessages(['status' => 'An active product must have an active variant.']);
            }

            $lockedProduct->fill($attributes);
            if (isset($attributes['status'])) {
                $lockedProduct->archived_at = $status === ProductStatus::Archived ? ($lockedProduct->archived_at ?? now()) : null;
            }
            $lockedProduct->save();
            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));

            return $lockedProduct;
        });

        return $updatedProduct->load(['variants', 'images']);
    }
}
