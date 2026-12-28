<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Models\Product;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * A seller's request to show a product on the home page (contracts/vendor.md §Requesting featuring).
 * It decides from the locked product row. No public page changes, so nothing is refreshed.
 */
class NominateProduct
{
    /**
     * @throws ApiException ILLEGAL_TRANSITION
     * @throws ModelNotFoundException<Product> the product was deleted meanwhile
     */
    public function handle(Product $product): Product
    {
        $nominatedProduct = DB::transaction(function () use ($product): Product {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);

            $this->ensureCanBeRequested($lockedProduct);
            $lockedProduct->fill([
                'featured_status' => FeaturedStatus::Nominated,
                'featured_nominated_at' => now(),
                'featured_at' => null,
                'featured_reviewed_by' => null,
            ])->save();

            return $lockedProduct;
        });

        return $nominatedProduct->load(['variants', 'images']);
    }

    /**
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function ensureCanBeRequested(Product $product): void
    {
        if (! in_array($product->featured_status, [FeaturedStatus::None, FeaturedStatus::Rejected], true)) {
            throw new ApiException(
                ErrorCode::IllegalTransition,
                "Product {$product->id}: featuring cannot be requested while it is {$product->featured_status->value}.",
            );
        }

        if (! $product->isOnSale()) {
            throw new ApiException(ErrorCode::IllegalTransition, "Product {$product->id}: only a product on sale can be featured.");
        }
    }
}
