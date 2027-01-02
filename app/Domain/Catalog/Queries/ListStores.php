<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Models\Category;
use App\Domain\Stores\Models\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * The public store directory (contracts/public.md §The store directory).
 */
class ListStores
{
    /**
     * One page of the open stores by name; with a category, only those that sell a product in it.
     *
     * @return LengthAwarePaginator<int, Store>
     */
    public function handle(?string $categorySlug): LengthAwarePaginator
    {
        $stores = Store::query()->sellable();

        if ($categorySlug !== null) {
            $stores->whereHas('products', fn (Builder $products) => $products
                ->publiclyListed()
                ->whereIn('category_id', Category::query()->inBranch($categorySlug)->select('id')));
        }

        return $stores->withPublicProductCount()
            ->orderBy('name')
            ->orderBy('id')
            ->paginate(24)
            ->withQueryString();
    }

    public function openStoreCount(): int
    {
        return Store::query()->sellable()->count();
    }
}
