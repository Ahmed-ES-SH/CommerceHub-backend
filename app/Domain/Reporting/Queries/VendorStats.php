<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Reporting\Data\VendorFigures;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The numbers of the seller's Overview (contracts/vendor.md §Stats). They are read one after the
 * other: unlike the balance's, they don't have to add up.
 */
class VendorStats
{
    private const int SALES_DAYS = 30;

    private const int LIST_SIZE = 3;

    public function handle(Store $store): VendorFigures
    {
        $countedOrders = $this->countedOrders($store);

        return new VendorFigures(
            revenueCents: (int) $countedOrders->sum('grand_total_cents'),
            bestSellers: $this->bestSellers($store, $countedOrders->clone()),
            lowStock: $this->lowStock($store),
        );
    }

    /**
     * The store's confirmed orders paid in the last 30 days, the edge included. A cancelled order is
     * no longer confirmed.
     *
     * @return Builder<Order>
     */
    private function countedOrders(Store $store): Builder
    {
        return Order::query()
            ->whereBelongsTo($store)
            ->where('orders.status', OrderStatus::Confirmed)
            ->where('orders.paid_at', '>=', now()->subDays(self::SALES_DAYS));
    }

    /**
     * A line holds only its option, so the product comes through that. Name and photos are read from
     * the product as it is now.
     *
     * @param  Builder<Order>  $countedOrders
     * @return Collection<int, Product>
     */
    private function bestSellers(Store $store, Builder $countedOrders): Collection
    {
        $unitsSold = $countedOrders
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.variant_id')
            ->groupBy('product_variants.product_id')
            ->select('product_variants.product_id')
            ->selectRaw('SUM(order_items.quantity) AS units_sold');

        // The sales are the store's already; this keeps the search to its own products.
        return Product::query()
            ->whereBelongsTo($store)
            ->joinSub($unitsSold, 'sales', 'sales.product_id', '=', 'products.id')
            ->select(['products.*', 'sales.units_sold'])
            ->withCasts(['units_sold' => 'integer'])
            ->with(['images' => fn (HasMany $images) => $images->orderBy('id')])
            ->orderByDesc('sales.units_sold')
            ->orderBy('products.id')
            ->limit(self::LIST_SIZE)
            ->get();
    }

    /**
     * The products on sale that are running out, each shown by its scarcest option. Unlike the product
     * list's `stock` filters, a sold-out option counts even when another option is well stocked.
     *
     * @return Collection<int, ProductVariant>
     */
    private function lowStock(Store $store): Collection
    {
        return ProductVariant::query()
            ->fromSub($this->scarcestOptions($store), 'product_variants')
            ->join('products', 'products.id', '=', 'product_variants.product_id')
            ->where('products.status', ProductStatus::Active)
            ->where('available', '<=', config('commerce.low_stock_max'))
            ->select('product_variants.*')
            ->withCasts(['variants_count' => 'integer'])
            ->with(['product.images' => fn (HasMany $images) => $images->orderBy('id')])
            ->orderBy('available')
            ->orderBy('product_variants.product_id')
            ->limit(self::LIST_SIZE)
            ->get();
    }

    /**
     * For each product, its active option with the fewest units available, with `available` and the
     * product's number of active options as `variants_count`.
     *
     * @return Builder<ProductVariant>
     */
    private function scarcestOptions(Store $store): Builder
    {
        // The window counts every active option, before DISTINCT ON keeps the first of each product.
        return ProductVariant::query()
            ->whereBelongsTo($store)
            ->where('status', VariantStatus::Active)
            ->distinct('product_id')
            ->select('product_variants.*')
            ->selectRaw('on_hand - reserved AS available')
            ->selectRaw('COUNT(*) OVER (PARTITION BY product_id) AS variants_count')
            ->orderBy('product_id')
            ->orderBy('available')
            ->orderBy('position')
            ->orderBy('id');
    }
}
