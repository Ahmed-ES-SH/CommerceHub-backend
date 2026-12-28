<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Enums\FeaturedDecision;
use App\Domain\Catalog\Models\Product;
use App\Domain\Identity\Models\User;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Saves a platform admin's decision about a featured product (contracts/admin.md §Deciding). It
 * decides from the locked product row. The store isn't locked: a suspension a moment later hides the
 * product anyway.
 */
class ModerateFeaturedProduct
{
    /**
     * @throws ApiException ILLEGAL_TRANSITION
     * @throws ModelNotFoundException<Product> the product was deleted meanwhile
     */
    public function handle(Product $product, FeaturedDecision $decision, User $admin): void
    {
        DB::transaction(function () use ($product, $decision, $admin): void {
            $lockedProduct = Product::query()->lockForUpdate()->findOrFail($product->id);

            $this->ensureAllowed($lockedProduct, $decision);
            $lockedProduct->fill([
                'featured_status' => $decision->leadsTo(),
                'featured_at' => $decision->putsOnHomePage() ? now() : null,
                'featured_reviewed_by' => $admin->id,
            ])->save();

            if ($decision->changesHomePage()) {
                DB::afterCommit(fn () => dispatch(RevalidateStorefront::forPlatformHome()));
            }
        });
    }

    /**
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function ensureAllowed(Product $product, FeaturedDecision $decision): void
    {
        if (! $decision->canStartFrom($product->featured_status)) {
            throw new ApiException(
                ErrorCode::IllegalTransition,
                "Product {$product->id}: cannot {$decision->value} it while it is {$product->featured_status->value}.",
            );
        }

        if ($decision->putsOnHomePage() && ! $product->isOnSale()) {
            throw new ApiException(ErrorCode::IllegalTransition, "Product {$product->id}: only a product on sale can be featured.");
        }
    }
}
