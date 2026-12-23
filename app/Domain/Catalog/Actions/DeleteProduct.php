<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a product that no order holds, with its image files (US-CAT-03 AC2, contracts/vendor.md
 * §Deleting and archiving a product). An ordered product stays, because order items keep referencing
 * its variants; the seller archives it through its status instead.
 */
class DeleteProduct
{
    private const string FOREIGN_KEY_VIOLATION = '23503';

    private const string ORDERED_VARIANT_CONSTRAINT = 'order_items_variant_foreign';

    /**
     * @throws ApiException PRODUCT_IN_ORDERS
     */
    public function handle(Product $product, Store $store): void
    {
        try {
            DB::transaction(function () use ($product, $store): void {
                if ($this->hasBeenOrdered($product)) {
                    throw $this->refusal();
                }

                $this->delete($product);
                DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
            });
        } catch (QueryException $exception) {
            throw $this->wasOrderedMeanwhile($exception) ? $this->refusal($exception) : $exception;
        }
    }

    private function hasBeenOrdered(Product $product): bool
    {
        return OrderItem::query()
            ->whereIn('variant_id', $product->variants()->select('id'))
            ->exists();
    }

    /**
     * An order placed after the check above makes the database refuse the delete.
     */
    private function wasOrderedMeanwhile(QueryException $exception): bool
    {
        return $exception->getCode() === self::FOREIGN_KEY_VIOLATION
            && str_contains($exception->getMessage(), self::ORDERED_VARIANT_CONSTRAINT);
    }

    private function refusal(?QueryException $previous = null): ApiException
    {
        return new ApiException(ErrorCode::ProductInOrders, 'A product with orders cannot be deleted. Archive it instead.', previous: $previous);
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
