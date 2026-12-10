<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Models\Product;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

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
        $escapedTerm = addcslashes($term, '%_\\');

        return Product::query()
            ->publiclyListed()
            ->withCardRelations()
            ->whereRaw('products.name ILIKE ?', ['%'.$escapedTerm.'%'])
            ->orderByRaw('similarity(products.name, ?) DESC', [$term])
            ->orderBy('products.id')
            ->paginate($perPage)
            ->withQueryString();
    }
}
