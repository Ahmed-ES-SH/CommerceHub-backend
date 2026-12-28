<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Searches publicly listed products by name (research R16).
 */
class SearchProducts
{
    /**
     * @return LengthAwarePaginator<int, Product>
     */
    public function handle(string $term, int $perPage = 20): LengthAwarePaginator
    {
        return $this->matching($term)
            ->withCardRelations()
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * The products on sale whose name contains the term, the closest names first. `%`, `_` and `\`
     * are matched as written. The admin's search uses it too.
     *
     * @return Builder<Product>
     */
    public function matching(string $term): Builder
    {
        $escapedTerm = addcslashes($term, '%_\\');

        return Product::query()
            ->publiclyListed()
            ->whereRaw('products.name ILIKE ?', ['%'.$escapedTerm.'%'])
            ->orderByRaw('similarity(products.name, ?) DESC', [$term])
            ->orderBy('products.id');
    }
}
