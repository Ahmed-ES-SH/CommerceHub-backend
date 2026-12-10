<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Stores\Models\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class StoreProducts
{
    /** @return LengthAwarePaginator<int, Product> */
    public function handle(Store $store, ?string $categorySlug): LengthAwarePaginator
    {
        $products = $store->products()->where('status', ProductStatus::Active)->withCardRelations();

        if ($categorySlug !== null) {
            $category = Category::query()->where('slug', $categorySlug)->first();
            $categoryIds = $category === null ? [] : [$category->id];

            if ($category !== null && $category->parent_id === null) {
                $categoryIds = array_merge($categoryIds, $category->children()->pluck('id')->all());
            }

            $products->whereIn('category_id', $categoryIds);
        }

        return $products->orderByDesc('id')->paginate(24)->withQueryString();
    }
}
