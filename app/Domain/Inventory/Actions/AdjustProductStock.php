<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Data\StockMove;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Exceptions\StockChanged;
use App\Domain\Inventory\StockLedger;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * A vendor's stock change for several variants of one product, all of them or none (US-CAT-03,
 * `POST /api/vendor/products/{id}/stock-adjustments`).
 *
 * Only the variant rows are locked, never the product, and in id order, the order StockLedger moves
 * an order's lines in, so the two cannot deadlock.
 */
class AdjustProductStock
{
    public function __construct(private StockLedger $stockLedger) {}

    /**
     * @param  array<int, array{delta: int, on_hand_seen: int}>  $changes  keyed by variant id
     * @return Collection<int, ProductVariant> the changed variants as they are now, by id
     *
     * @throws ModelNotFoundException<ProductVariant> when a variant is not the product's
     * @throws StockChanged when a variant's `on_hand` is not the one seen, or would fall below `reserved`
     */
    public function handle(Product $product, Store $store, User $vendor, array $changes, ?string $note): Collection
    {
        return DB::transaction(function () use ($product, $store, $vendor, $changes, $note): Collection {
            $variants = $this->lockVariants($product, array_keys($changes));
            $this->applyToLocked($variants, $changes, $vendor, $note);
            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));

            return $variants->fresh();
        });
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants  locked, by id
     * @param  array<int, array{delta: int, on_hand_seen: int}>  $changes  keyed by variant id
     *
     * @throws StockChanged
     */
    private function applyToLocked(Collection $variants, array $changes, User $vendor, ?string $note): void
    {
        foreach ($variants as $variant) {
            ['delta' => $delta, 'on_hand_seen' => $onHandSeen] = $changes[$variant->id];
            $move = new StockMove(
                $variant->store_id, $variant->id, null, InventoryMovementType::Adjustment,
                $delta, 0, OrderActorType::Vendor, $vendor->id, $note,
            );

            // The ledger refuses a result below `reserved`; the rollback then undoes the rows before it.
            if ($variant->on_hand !== $onHandSeen || ! $this->stockLedger->apply($move)) {
                throw new StockChanged($variants);
            }
        }
    }

    /**
     * `FOR NO KEY UPDATE` is the lock the ledger's own update takes. `FOR UPDATE` would also wait for
     * the key locks that a new order's lines take on their variants in cart order, and could deadlock
     * with checkout.
     *
     * @param  list<int>  $variantIds
     * @return Collection<int, ProductVariant> by id
     *
     * @throws ModelNotFoundException<ProductVariant>
     */
    private function lockVariants(Product $product, array $variantIds): Collection
    {
        return ProductVariant::query()
            ->where('product_id', $product->id)
            ->orderBy('id')
            ->lock('for no key update')
            ->findOrFail($variantIds);
    }
}
