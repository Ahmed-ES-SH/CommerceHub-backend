<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Enums\SearchSort;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Stores\Models\Store;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Searches publicly listed products by name (research R16, contracts/public.md §Search).
 */
class SearchProducts
{
    private const int MIN_TERM_LENGTH = 2;

    /**
     * One page of the matches, of one store when its address is given, the closest names first
     * without a sort.
     *
     * @return LengthAwarePaginator<int, Product>
     */
    public function handle(string $term, ?string $storeSlug, ?SearchSort $sort, int $perPage = 20): LengthAwarePaginator
    {
        $products = $this->found($term)->withCardRelations();

        if ($storeSlug !== null) {
            $products->whereRelation('store', 'slug', $storeSlug);
        }

        match ($sort) {
            SearchSort::PriceAsc => $this->orderByPrice($products, 'ASC'),
            SearchSort::PriceDesc => $this->orderByPrice($products, 'DESC'),
            null => $this->orderByCloseness($products, $term),
        };

        return $products->orderBy('products.id')->paginate($perPage)->withQueryString();
    }

    /**
     * The products on sale whose name contains the term, the closest names first. The admin's search
     * uses it too.
     *
     * @return Builder<Product>
     */
    public function matching(string $term): Builder
    {
        $products = $this->found($term);
        $this->orderByCloseness($products, $term);

        return $products->orderBy('products.id');
    }

    /**
     * What the shopper's search sends besides its page: the counts over every match, whatever store
     * and page were asked for.
     *
     * @return array{all_total: int, open_stores: int, stores: list<array{slug: string, name: string, theme: object, matches: int}>}
     */
    public function summary(string $term): array
    {
        $stores = $this->storesWithMatches($term);

        return [
            'all_total' => (int) array_sum(array_column($stores, 'matches')),
            'open_stores' => Store::query()->sellable()->count(),
            'stores' => $stores,
        ];
    }

    /**
     * Every match, in no order.
     *
     * @return Builder<Product>
     */
    private function found(string $term): Builder
    {
        return Product::query()->publiclyListed()->nameContains($term, self::MIN_TERM_LENGTH);
    }

    /**
     * Every store with a match, the one with most first.
     *
     * @return list<array{slug: string, name: string, theme: object, matches: int}>
     */
    private function storesWithMatches(string $term): array
    {
        $matchesPerStore = $this->found($term)
            ->toBase()
            ->select('products.store_id')
            ->selectRaw('COUNT(*) AS matches')
            ->groupBy('products.store_id');

        return Store::query()
            ->joinSub($matchesPerStore, 'found', 'found.store_id', '=', 'stores.id')
            ->orderByDesc('found.matches')
            ->orderBy('stores.name')
            ->orderBy('stores.slug')
            ->get(['stores.slug', 'stores.name', 'stores.theme', 'found.matches'])
            ->map(fn (Store $store): array => [
                'slug' => $store->slug,
                'name' => $store->name,
                'theme' => (object) $store->theme,
                'matches' => (int) $store->getAttribute('matches'),
            ])
            ->all();
    }

    /**
     * @param  Builder<Product>  $products
     */
    private function orderByCloseness(Builder $products, string $term): void
    {
        $products->orderByRaw('similarity(normalize_search_text(products.name), normalize_search_text(?)) DESC', [$term]);
    }

    /**
     * Orders by the price a product card shows, its cheapest active variant's. A product without one
     * comes last either way.
     *
     * @param  Builder<Product>  $products
     * @param  'ASC'|'DESC'  $direction
     */
    private function orderByPrice(Builder $products, string $direction): void
    {
        $products
            ->withMin(['variants as price_from_cents' => fn (Builder $variants) => $variants->where('status', VariantStatus::Active)], 'price_cents')
            ->orderByRaw("price_from_cents {$direction} NULLS LAST");
    }
}
