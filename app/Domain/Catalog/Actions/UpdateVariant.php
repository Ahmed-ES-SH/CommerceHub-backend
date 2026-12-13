<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\CatalogLimits;
use App\Domain\Catalog\Support\OptionNames;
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

            $this->guardProductLimits($lockedProduct, $lockedVariant, $targetStatus, $attributes);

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

    /**
     * Guards the limits a variant change could break (data-model.md `Product`). The number of
     * active variants only matters when the change turns an archived variant active; the option
     * names only matter when it turns an archived variant active or gives a variant that stays
     * active a different set of option names. A change that touches neither is never refused, so
     * a product that was saved before the limits existed can still be edited.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function guardProductLimits(Product $product, ProductVariant $variant, VariantStatus $targetStatus, array $attributes): void
    {
        $turnsActive = $variant->status === VariantStatus::Archived && $targetStatus === VariantStatus::Active;

        if (! $turnsActive && ! $this->changesOptionNames($variant, $targetStatus, $attributes)) {
            return;
        }

        $otherActiveVariants = ProductVariant::query()
            ->where('product_id', $product->id)
            ->where('status', VariantStatus::Active)
            ->whereKeyNot($variant->id)
            ->get(['attributes']);

        if ($turnsActive && $otherActiveVariants->count() + 1 > CatalogLimits::MAX_VARIANTS) {
            throw ValidationException::withMessages([
                'status' => 'A product may have at most '.CatalogLimits::MAX_VARIANTS.' active variants.',
            ]);
        }

        $variantAttributes = array_key_exists('attributes', $attributes)
            ? $attributes['attributes']
            : ($variant->attributes ?? []);

        $attributeSets = $otherActiveVariants
            ->map(fn (ProductVariant $otherVariant): array => $otherVariant->attributes ?? [])
            ->all();
        $attributeSets[] = $variantAttributes;

        if (OptionNames::exceedLimit($attributeSets)) {
            throw ValidationException::withMessages([
                'attributes' => 'A product may have at most '.CatalogLimits::MAX_OPTION_NAMES.' option names.',
            ]);
        }
    }

    /**
     * Whether the change gives a variant that stays active a different set of option names. The
     * variant being updated is left out of the others, so renaming the only option name it
     * carries stays possible.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function changesOptionNames(ProductVariant $variant, VariantStatus $targetStatus, array $attributes): bool
    {
        if ($variant->status !== VariantStatus::Active || $targetStatus !== VariantStatus::Active) {
            return false;
        }

        if (! array_key_exists('attributes', $attributes)) {
            return false;
        }

        return ! OptionNames::sameSet($variant->attributes ?? [], $attributes['attributes']);
    }
}
