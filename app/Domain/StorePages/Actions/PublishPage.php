<?php

namespace App\Domain\StorePages\Actions;

use App\Domain\StorePages\Exceptions\PageChanged;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes the draft the page that shoppers see (contracts/vendor.md §Publishing). The row is locked,
 * so what is published is the version the seller saw, never a save that came in meanwhile.
 */
class PublishPage
{
    /**
     * @throws PageChanged the draft isn't the version that was seen
     * @throws ValidationException the draft is empty
     */
    public function handle(Store $store, int $versionSeen): StorePage
    {
        return DB::transaction(function () use ($store, $versionSeen): StorePage {
            // A store without a row reads as an empty draft, which can't be published: no row is made.
            $page = StorePage::query()->where('store_id', $store->id)->lockForUpdate()->first() ?? new StorePage;

            if ($page->draft_version !== $versionSeen) {
                throw new PageChanged;
            }

            if ($page->draft_sections === []) {
                throw ValidationException::withMessages(['sections' => 'An empty page cannot be published.']);
            }

            if (! $page->isDraftPublished()) {
                $page->update(['published_sections' => $page->draft_sections, 'published_at' => now()]);
                DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
            }

            return $page;
        });
    }
}
