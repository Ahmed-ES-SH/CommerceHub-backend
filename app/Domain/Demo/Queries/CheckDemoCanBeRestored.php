<?php

namespace App\Domain\Demo\Queries;

use App\Domain\Catalog\Models\Category;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * What has to be true before the demo may be restored. Everything here is asked before anything is
 * written, so a refused restore changes nothing.
 */
class CheckDemoCanBeRestored
{
    /**
     * @param  list<string>  $slugs  of the categories the sample products are in
     * @return Collection<string, int> id by slug
     *
     * @throws RuntimeException when one of them is not a second-level category
     */
    public function categoryIds(array $slugs): Collection
    {
        $ids = Category::query()->whereIn('slug', $slugs)->whereNotNull('parent_id')->pluck('id', 'slug');
        $missing = array_diff($slugs, $ids->keys()->all());

        if ($missing !== []) {
            throw new RuntimeException('The demo needs these second-level categories, which are missing: '.implode(', ', $missing).'.');
        }

        return $ids;
    }

    /**
     * The demo store is the demo vendor's store at the demo address, never any other one.
     *
     * @return Store|null null before the first restore
     *
     * @throws RuntimeException when another store has the address, or the demo vendor's store has another one
     */
    public function demoStore(string $vendorEmail, string $slug): ?Store
    {
        $atAddress = Store::query()->where('slug', $slug)->first();
        $ofVendor = User::query()->where('email', $vendorEmail)->first()?->store;

        if ($atAddress?->id !== $ofVendor?->id) {
            throw new RuntimeException("The demo store must be the demo vendor's store at [{$slug}]: another store has that address, or the demo vendor's store has another one.");
        }

        return $ofVendor;
    }

    /**
     * The restore gives these accounts a known state, so it must never take over a person's own one.
     *
     * @param  list<string>  $emails  of the demo's people
     *
     * @throws RuntimeException
     */
    public function ensureNoRealAccountHas(array $emails): void
    {
        $taken = User::query()->whereIn('email', $emails)->where('is_demo', false)->pluck('email');

        if ($taken->isNotEmpty()) {
            throw new RuntimeException('These demo addresses belong to accounts that are not demo accounts: '.$taken->implode(', ').'.');
        }
    }
}
