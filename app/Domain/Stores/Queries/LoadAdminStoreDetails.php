<?php

namespace App\Domain\Stores\Queries;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Ledger\Queries\StoreBalance;
use App\Domain\Stores\Data\AdminStoreDetails;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Loads one store as the platform admin reviews it (contracts/admin.md `AdminStoreDetails`), with a
 * number of queries that doesn't grow with its history or its products.
 */
class LoadAdminStoreDetails
{
    private const int WINDOW_PHOTOS = 3;

    public function __construct(private readonly StoreBalance $storeBalance) {}

    public function handle(Store $store): AdminStoreDetails
    {
        $loaded = Store::query()
            ->withAdminSummary()
            ->with(['statusChanges' => fn (HasMany $changes) => $changes->with('actor')->latest('created_at')->latest('id')])
            ->withCount([
                'products as all_products_count',
                'orders as all_orders_count',
                'newsletterSubscribers as active_subscribers_count' => fn (Builder $subscribers) => $subscribers->whereNull('unsubscribed_at'),
            ])
            ->withSum('payouts as paid_out_cents', 'amount_cents')
            ->findOrFail($store->id);

        return new AdminStoreDetails($loaded, $this->storeBalance->handle($loaded), $this->windowPhotos($loaded));
    }

    /**
     * The first photo of each of the newest active products that have one. The store itself needn't be
     * on sale: a waiting store is judged by these.
     *
     * @return Collection<int, ProductImage>
     */
    private function windowPhotos(Store $store): Collection
    {
        return $store->products()
            ->where('status', ProductStatus::Active)
            ->whereHas('images')
            ->with(['images' => fn (HasMany $images) => $images->orderBy('id')])
            ->orderByDesc('id')
            ->limit(self::WINDOW_PHOTOS)
            ->get()
            ->toBase()
            ->flatMap(fn (Product $product) => $product->images->take(1));
    }
}
