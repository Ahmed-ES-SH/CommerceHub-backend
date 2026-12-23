<?php

namespace App\Domain\Catalog\Data;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VendorProductSort;
use App\Domain\Catalog\Enums\VendorStockFilter;

/**
 * What the seller asked the product list for; null is "not asked".
 */
final readonly class VendorProductFilters
{
    public function __construct(
        public ?string $search,
        public ?ProductStatus $status,
        public ?VendorStockFilter $stock,
        public ?VendorProductSort $sort,
    ) {}
}
