<?php

namespace App\Domain\Reporting\Data;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use Illuminate\Database\Eloquent\Collection;

/**
 * The numbers of the seller's Overview (contracts/vendor.md §Stats).
 */
final readonly class VendorFigures
{
    /**
     * @param  Collection<int, Product>  $bestSellers  each with its `units_sold` and photos
     * @param  Collection<int, ProductVariant>  $lowStock  one option per product, the scarcest, with
     *                                                     `variants_count` and its product's photos
     */
    public function __construct(
        public int $revenueCents,
        public Collection $bestSellers,
        public Collection $lowStock,
    ) {}
}
