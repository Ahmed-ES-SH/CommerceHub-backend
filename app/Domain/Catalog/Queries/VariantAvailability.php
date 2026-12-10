<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Stores\Models\Store;

class VariantAvailability
{
    /**
     * @param  array<int, int>  $variantIds
     * @return array<int, array{variant_id: int, available: int, purchasable: bool}>
     */
    public function handle(array $variantIds): array
    {
        $variants = ProductVariant::query()
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->join('stores', 'stores.id', '=', 'products.store_id')
            ->whereIn('product_variants.id', $variantIds)
            ->select([
                'product_variants.id',
                'product_variants.on_hand',
                'product_variants.reserved',
                'product_variants.status',
                'products.status as product_status',
                'stores.status as store_status',
            ])
            ->orderBy('product_variants.id')
            ->get();

        return $variants->map(function (ProductVariant $variant): array {
            $store = (new Store)->setRawAttributes(['status' => $variant->getAttribute('store_status')]);

            return [
                'variant_id' => (int) $variant->getKey(),
                'available' => (int) $variant->on_hand - (int) $variant->reserved,
                'purchasable' => $variant->status === VariantStatus::Active
                    && ProductStatus::from($variant->getAttribute('product_status')) === ProductStatus::Active
                    && $store->canSell(),
            ];
        })->all();
    }
}
