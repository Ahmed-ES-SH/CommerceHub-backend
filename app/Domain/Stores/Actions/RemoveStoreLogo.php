<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * Removes a store's logo (US-STORE-06); its files are deleted only after commit. A store without a
 * logo is returned unchanged.
 */
class RemoveStoreLogo
{
    public function handle(Store $store): Store
    {
        $oldKey = DB::transaction(function () use ($store): ?string {
            $lockedStore = Store::query()->lockForUpdate()->findOrFail($store->id);
            $oldKey = $lockedStore->logo_object_key;

            if ($oldKey !== null) {
                $lockedStore->logo_object_key = null;
                $lockedStore->save();
            }

            return $oldKey;
        });

        if ($oldKey === null) {
            return $store->refresh();
        }

        DB::afterCommit(function () use ($oldKey, $store): void {
            dispatch(new DeleteStoredObjects(ImageProcessor::logoPaths($oldKey)));
            dispatch(RevalidateStorefront::forStore($store));
            dispatch(RevalidateStorefront::forPlatformHome());
        });

        return $store->refresh();
    }
}
