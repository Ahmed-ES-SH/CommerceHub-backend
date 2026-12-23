<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * Updates public store details and revalidates affected storefront pages when they change. The new
 * values are worked out on the locked row, so two saves at once can't lose each other's change.
 */
class UpdateStoreDetails
{
    /**
     * @param  array{name?: string, description?: string, theme?: array{primary_color: string, font: string}}  $attributes
     */
    public function handle(Store $store, array $attributes): Store
    {
        DB::transaction(function () use ($store, $attributes): void {
            $locked = Store::query()->lockForUpdate()->findOrFail($store->id);
            $locked->fill(array_intersect_key($attributes, array_flip(['name', 'description'])));

            if (isset($attributes['theme'])) {
                $this->changeTheme($locked, $attributes['theme']);
            }

            if ($locked->isDirty(['name', 'description', 'theme'])) {
                $locked->save();
                DB::afterCommit(function () use ($locked): void {
                    dispatch(RevalidateStorefront::forStore($locked));
                    dispatch(RevalidateStorefront::forPlatformHome());
                });
            }
        });

        return $store->refresh();
    }

    /**
     * The themes are compared as arrays, because jsonb doesn't keep key order and the same theme
     * would otherwise look changed.
     *
     * @param  array{primary_color: string, font: string}  $picked
     */
    private function changeTheme(Store $store, array $picked): void
    {
        $theme = $store->themeWith($picked);

        if ($theme != $store->theme) {
            $store->theme = $theme;
        }
    }
}
