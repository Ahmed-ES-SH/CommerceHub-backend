<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * A product that was never ordered is deleted with its image files; an ordered product is archived
 * instead, because order items keep referencing its variants (US-CAT-03 AC2, data-model.md `Product`).
 */
class DeleteOrArchiveProduct
{
    /**
     * @return bool true when the product was deleted, false when it was archived
     */
    public function handle(Product $product, Store $store): bool
    {
        return DB::transaction(function () use ($product, $store): bool {
            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));

            if ($this->hasBeenOrdered($product)) {
                $this->archive($product);

                return false;
            }

            $this->delete($product);

            return true;
        });
    }

    private function hasBeenOrdered(Product $product): bool
    {
        return OrderItem::query()
            ->whereIn('variant_id', $product->variants()->select('id'))
            ->exists();
    }

    private function archive(Product $product): void
    {
        if ($product->status !== ProductStatus::Archived) {
            $product->forceFill(['status' => ProductStatus::Archived, 'archived_at' => now()])->save();
        }

        $product->variants()->where('status', VariantStatus::Active)->update(['status' => VariantStatus::Archived]);
    }

    private function delete(Product $product): void
    {
        $paths = $product->images()->get()
            ->flatMap(fn (ProductImage $image): array => ImageProcessor::productImagePaths($image->object_key))
            ->all();

        $product->delete();

        if ($paths !== []) {
            DB::afterCommit(fn () => dispatch(new DeleteStoredObjects($paths)));
        }
    }
}
