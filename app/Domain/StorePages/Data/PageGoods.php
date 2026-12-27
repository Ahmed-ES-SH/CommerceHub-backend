<?php

namespace App\Domain\StorePages\Data;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use Illuminate\Support\Collection;

/**
 * What a landing page's sections show (contracts/vendor.md §The goods).
 */
final readonly class PageGoods
{
    /**
     * @param  bool  $forShoppers  shoppers get nothing about hidden products and unused categories
     * @param  Collection<int, Product>  $products  with their card relations
     * @param  Collection<int, ProductImage>  $photos  each with its product
     * @param  Collection<int, Category>  $categories  those of the products
     * @param  Collection<int, list<int>>  $productIdsByCategory  keyed by category id
     * @param  Collection<int, Product>  $hiddenProducts  picked but not active, with their images
     * @param  Collection<int, Category>  $unusedCategories  picked but not among $categories
     */
    public function __construct(
        public bool $forShoppers,
        public Collection $products,
        public Collection $photos,
        public Collection $categories,
        public Collection $productIdsByCategory,
        public Collection $hiddenProducts,
        public Collection $unusedCategories,
    ) {}
}
