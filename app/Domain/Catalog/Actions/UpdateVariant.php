<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class UpdateVariant
{
    /** @param array<string, mixed> $attributes */
    public function handle(ProductVariant $variant, Product $product, Store $store, array $attributes): ProductVariant
    {
        DB::transaction(function () use ($variant, $product, $store, $attributes): void {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);
            $lockedVariant = ProductVariant::query()->lockForUpdate()->findOrFail($variant->id);
            $targetStatus = isset($attributes['status'])
                ? VariantStatus::from($attributes['status'])
                : $lockedVariant->status;

            if ($targetStatus === VariantStatus::Archived
                && $lockedProduct->status === ProductStatus::Active
                && $lockedVariant->status === VariantStatus::Active
                && ProductVariant::query()->where('product_id', $lockedProduct->id)->where('status', VariantStatus::Active)->count() === 1) {
                throw ValidationException::withMessages(['status' => 'An active product must have an active variant.']);
            }

            $variantAttributes = $attributes;
            if (isset($variantAttributes['status'])) {
                $variantAttributes['status'] = $targetStatus;
            }
            if (array_key_exists('attributes', $variantAttributes)) {
                $variantAttributes['options_signature'] = OptionsSignature::from($variantAttributes['attributes']);
            }
            $lockedVariant->fill($variantAttributes);
            $lockedVariant->save();
            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
        });

        return $variant->refresh();
    }
}
