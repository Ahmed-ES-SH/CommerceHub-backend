<?php

namespace App\Domain\Catalog\Queries;

use App\Domain\Catalog\Data\VendorProductFilters;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Enums\VendorProductSort;
use App\Domain\Catalog\Enums\VendorStockFilter;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The seller's product list and its counts (contracts/vendor.md §Product list). Each product's
 * numbers come from its active variants, added up in one joined subquery, so filtering, sorting,
 * counting and the answer read the same values and the number of queries stays the same however
 * many products there are.
 */
class ListVendorProducts
{
    /** Only an active product can be low or sold out. Both conditions read the `totals` join. */
    private const string LOW_STOCK = "(products.status = 'active' AND COALESCE(totals.has_low_variant, FALSE))";

    private const string SOLD_OUT = "(products.status = 'active' AND COALESCE(totals.is_all_out, FALSE))";

    private const string STATUS_ORDER = "CASE products.status WHEN 'active' THEN 1 WHEN 'draft' THEN 2 ELSE 3 END";

    /**
     * The store's matching products in the order to list them, with their numbers, their active
     * variants and their photos.
     *
     * @return Builder<Product>
     */
    public function products(Store $store, VendorProductFilters $filters): Builder
    {
        $products = $this->matching($store, $filters->search);

        $this->addListedData($products);
        $this->filter($products, $filters);
        $this->order($products, $filters->sort);

        return $products;
    }

    /**
     * How many matching products there are in all, by status and by stock level.
     *
     * @return array<string, int>
     */
    public function counts(Store $store, ?string $search): array
    {
        $counts = $this->matching($store, $search)
            ->toBase()
            ->selectRaw('COUNT(*) AS "all"')
            ->selectRaw("COUNT(*) FILTER (WHERE products.status = 'active') AS active")
            ->selectRaw("COUNT(*) FILTER (WHERE products.status = 'draft') AS draft")
            ->selectRaw("COUNT(*) FILTER (WHERE products.status = 'archived') AS archived")
            ->selectRaw('COUNT(*) FILTER (WHERE '.self::LOW_STOCK.') AS low_stock')
            ->selectRaw('COUNT(*) FILTER (WHERE '.self::SOLD_OUT.') AS sold_out')
            ->first();

        return array_map(intval(...), (array) $counts);
    }

    /**
     * The store's products whose name or a variant's SKU contains the search, or all of them without
     * one, each joined to its totals. Only the name is compared in its search form
     * (Product::nameContains()). `%`, `_` and `\` are matched as written.
     *
     * @return Builder<Product>
     */
    private function matching(Store $store, ?string $search): Builder
    {
        $products = Product::query()
            ->whereBelongsTo($store)
            ->leftJoinSub($this->activeVariantTotals($store), 'totals', 'totals.product_id', '=', 'products.id');

        if ($search === null) {
            return $products;
        }

        $skuPattern = '%'.addcslashes($search, '\%_').'%';

        return $products->where(fn (Builder $match) => $match
            ->nameContains($search)
            ->orWhereHas('variants', fn (Builder $variants) => $variants->where('sku', 'ilike', $skuPattern)));
    }

    /**
     * One row for each of the store's products that has an active variant: what those add up to. The
     * compare-at price is the cheapest variant's.
     *
     * @return Builder<ProductVariant>
     */
    private function activeVariantTotals(Store $store): Builder
    {
        return ProductVariant::query()
            ->whereBelongsTo($store)
            ->where('status', VariantStatus::Active)
            ->groupBy('product_id')
            ->select('product_id')
            ->selectRaw('MIN(price_cents) AS price_from_cents')
            ->selectRaw('MAX(price_cents) AS price_to_cents')
            ->selectRaw('(ARRAY_AGG(compare_at_price_cents ORDER BY price_cents, position, id))[1] AS compare_at_from_cents')
            ->selectRaw('SUM(on_hand) AS on_hand')
            ->selectRaw('SUM(reserved) AS reserved')
            ->selectRaw('SUM(on_hand - reserved) AS available')
            ->selectRaw('COUNT(*) AS variants_count')
            ->selectRaw('BOOL_OR(on_hand - reserved BETWEEN 1 AND ?) AS has_low_variant', [config('commerce.low_stock_max')])
            ->selectRaw('BOOL_AND(on_hand = reserved) AS is_all_out');
    }

    /**
     * Selects what the list sends about each product besides its own fields.
     *
     * @param  Builder<Product>  $products
     */
    private function addListedData(Builder $products): void
    {
        $products
            ->select(['products.*', 'totals.price_from_cents', 'totals.price_to_cents', 'totals.compare_at_from_cents'])
            ->selectRaw('COALESCE(totals.on_hand, 0) AS on_hand')
            ->selectRaw('COALESCE(totals.reserved, 0) AS reserved')
            ->selectRaw('COALESCE(totals.available, 0) AS available')
            ->selectRaw('COALESCE(totals.variants_count, 0) AS variants_count')
            ->selectRaw(self::LOW_STOCK.' AS low_stock')
            ->selectRaw(self::SOLD_OUT.' AS sold_out')
            ->with([
                'variants' => fn (HasMany $variants) => $variants->where('status', VariantStatus::Active)->orderBy('id'),
                'images' => fn (HasMany $images) => $images->orderBy('id'),
            ]);
    }

    /**
     * @param  Builder<Product>  $products
     */
    private function filter(Builder $products, VendorProductFilters $filters): void
    {
        $products
            ->when($filters->status, fn (Builder $query, ProductStatus $wanted) => $query->where('products.status', $wanted))
            ->when($filters->stock, fn (Builder $query, VendorStockFilter $wanted) => $query->whereRaw(match ($wanted) {
                VendorStockFilter::Low => self::LOW_STOCK,
                VendorStockFilter::SoldOut => self::SOLD_OUT,
            }));
    }

    /**
     * Without a sort, and between products that tie, the newest comes first, so a product never shows
     * on two pages.
     *
     * @param  Builder<Product>  $products
     */
    private function order(Builder $products, ?VendorProductSort $sort): void
    {
        match ($sort) {
            VendorProductSort::Name => $products->orderBy('products.name'),
            VendorProductSort::NameDesc => $products->orderByDesc('products.name'),
            VendorProductSort::Price => $products->orderByRaw('price_from_cents ASC NULLS LAST'),
            VendorProductSort::PriceDesc => $products->orderByRaw('price_from_cents DESC NULLS LAST'),
            VendorProductSort::Stock => $products->orderBy('available'),
            VendorProductSort::StockDesc => $products->orderByDesc('available'),
            VendorProductSort::Status => $products->orderByRaw(self::STATUS_ORDER),
            VendorProductSort::StatusDesc => $products->orderByRaw(self::STATUS_ORDER.' DESC'),
            null => null,
        };

        $products->orderByDesc('products.created_at')->orderByDesc('products.id');
    }
}
