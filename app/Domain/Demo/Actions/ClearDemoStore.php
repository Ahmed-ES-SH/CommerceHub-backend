<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Payments\Actions\IgnoreWaitingPaymentEvents;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use LogicException;

/**
 * Deletes everything the demo store owns and leaves the store's own row. Every delete goes through
 * a relation of that one store, so no other seller's row is ever in reach. Runs inside the
 * restore's transaction, with the store locked.
 */
class ClearDemoStore
{
    public function __construct(private readonly IgnoreWaitingPaymentEvents $ignoreWaitingPaymentEvents) {}

    /**
     * @return list<string> the image files that nothing points to any more
     *
     * @throws LogicException for any store that is not marked as a demo store
     */
    public function handle(Store $store): array
    {
        if (! $store->is_demo) {
            throw new LogicException("Store {$store->id} is not a demo store, so nothing of it may be deleted.");
        }

        $unusedFiles = $this->imageFiles($store);

        // In this order: ledger entries hold orders and payouts, order items hold product options,
        // and orders hold coupons. The database takes what belongs to an order or a product.
        $store->ledgerEntries()->delete();
        $this->ignoreWaitingPaymentEvents->handle($store->orders()->pluck('id')->all());
        $store->orders()->delete();
        $store->payouts()->delete();
        $store->coupons()->delete();
        $store->newsletterSubscribers()->delete();
        $store->products()->delete();
        $store->statusChanges()->delete();

        return $unusedFiles;
    }

    /**
     * @return list<string>
     */
    private function imageFiles(Store $store): array
    {
        $files = ProductImage::query()
            ->where('store_id', $store->id)
            ->pluck('object_key')
            ->flatMap(fn (string $objectKey): array => ImageProcessor::productImagePaths($objectKey))
            ->all();

        return $store->logo_object_key === null
            ? $files
            : [...$files, ...ImageProcessor::logoPaths($store->logo_object_key)];
    }
}
