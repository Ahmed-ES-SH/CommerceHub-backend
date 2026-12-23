<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Exceptions\NotAStoreOwner;
use App\Domain\Stores\Exceptions\StoreNotWritable;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\DeleteStoreImages;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deletes a store that was never used (US-STORE-08, FR-048). Everything is checked on the locked row:
 * suspending and checkout lock the same row, so neither can slip in before the delete. The foreign
 * keys take what the store owns; its images are deleted only after commit.
 */
class DeleteStore
{
    /**
     * @param  string|null  $confirmedSlug  the address the seller sent with the delete, as stored
     *
     * @throws NotAStoreOwner when the user's store is already gone
     * @throws StoreNotWritable
     * @throws ApiException DEMO_RESTRICTED or STORE_HAS_HISTORY
     * @throws ValidationException when the address isn't this store's
     */
    public function handle(Store $store, User $vendor, ?string $confirmedSlug): void
    {
        DB::transaction(function () use ($store, $vendor, $confirmedSlug): void {
            $locked = $vendor->store()->lockForUpdate()->find($store->id) ?? throw new NotAStoreOwner;

            $this->ensureDeletable($locked, $vendor, $confirmedSlug);
            $locked->delete();

            DB::afterCommit(function () use ($locked): void {
                dispatch(new DeleteStoreImages($locked->id));
                dispatch(RevalidateStorefront::forStore($locked));
                dispatch(RevalidateStorefront::forPlatformHome());
            });
        });
    }

    /**
     * The order of the checks is part of the contract (contracts/vendor.md §Deleting the store).
     *
     * @throws StoreNotWritable|ApiException|ValidationException
     */
    private function ensureDeletable(Store $store, User $vendor, ?string $confirmedSlug): void
    {
        if (! $store->isWritable()) {
            throw new StoreNotWritable;
        }

        if ($vendor->is_demo || $store->is_demo) {
            throw new ApiException(ErrorCode::DemoRestricted, 'The demo store and the stores of demo accounts cannot be deleted.');
        }

        if ($confirmedSlug !== $store->slug) {
            throw ValidationException::withMessages(['slug' => "The slug must be your store's web address."]);
        }

        if ($store->hasHistory()) {
            throw new ApiException(ErrorCode::StoreHasHistory, 'A store with orders, payouts or ledger entries cannot be deleted.');
        }
    }
}
