<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * Updates public store details and revalidates affected storefront pages when they change.
 */
class UpdateStoreDetails
{
    /**
     * @param  array{name?: string, description?: ?string}  $attributes
     */
    public function handle(Store $store, array $attributes): Store
    {
        $store->fill(array_intersect_key($attributes, array_flip(['name', 'description'])));

        if ($store->isDirty(['name', 'description'])) {
            $store->save();
            DB::afterCommit(function () use ($store): void {
                dispatch(RevalidateStorefront::forStore($store));
                dispatch(RevalidateStorefront::forPlatformHome());
            });
        }

        return $store->refresh();
    }
}
