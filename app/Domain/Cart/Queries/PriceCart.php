<?php

namespace App\Domain\Cart\Queries;

use App\Domain\Cart\Data\CartAdjustment;
use App\Domain\Cart\Data\CartGroups;
use App\Domain\Cart\Data\CartLine;
use App\Domain\Cart\Data\CartStoreGroup;
use App\Domain\Cart\Enums\CartAdjustmentType;
use App\Domain\Catalog\Models\ProductVariant;
use Illuminate\Database\Eloquent\Collection;

/**
 * Turns variant ids and quantities into a cart with live prices and availability, grouped by
 * store (FR-020). A variant that is unknown, archived or of an inactive product appears only as a
 * `removed_unavailable` adjustment; a store that cannot sell keeps its group, so the cart page can
 * say so.
 */
class PriceCart
{
    /**
     * @param  array<int, int>  $quantities  variant id => quantity, in display order
     * @param  array<int, int>  $heldQuantities  variant id => units the shopper's own pending orders hold
     */
    public function handle(array $quantities, array $heldQuantities = []): CartGroups
    {
        $variants = $this->variants(array_keys($quantities));
        $stores = [];
        $linesByStore = [];
        $adjustments = [];

        foreach ($quantities as $variantId => $quantity) {
            $variant = $variants->get($variantId);

            if ($variant === null || ! $variant->isListed()) {
                $adjustments[] = new CartAdjustment($variantId, $variant?->product->publicName(), CartAdjustmentType::RemovedUnavailable, $quantity);

                continue;
            }

            $available = $variant->available() + ($heldQuantities[$variantId] ?? 0);
            $stores[$variant->store_id] = $variant->store;
            $linesByStore[$variant->store_id][] = new CartLine($variant, $quantity, $available);
        }

        $groups = [];

        foreach ($linesByStore as $storeId => $lines) {
            $groups[] = new CartStoreGroup($stores[$storeId], $lines);
        }

        return new CartGroups($groups, $adjustments);
    }

    /**
     * @param  list<int>  $variantIds
     * @return Collection<int, ProductVariant> keyed by id
     */
    private function variants(array $variantIds): Collection
    {
        return ProductVariant::query()
            ->with(['store', 'product.images'])
            ->whereKey($variantIds)
            ->get()
            ->keyBy('id');
    }
}
