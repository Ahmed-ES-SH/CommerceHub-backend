<?php

namespace Database\Seeders;

use App\Domain\Demo\Support\SamplePageSections;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\StorePages\Support\DefaultPage;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Gives a sample store the landing page of its data file. Only a missing page or the default one is
 * replaced, so a page its owner changed stays.
 */
class SampleStorePage
{
    /**
     * @param  array{name: string, description: string, page: list<array{type: string, props: array<string, mixed>}>}  $storeData
     * @param  Collection<string, int>  $categoryIds
     */
    public function seed(Store $store, array $storeData, Collection $categoryIds): void
    {
        DB::transaction(function () use ($store, $storeData, $categoryIds): void {
            $page = StorePage::query()->lockForUpdate()->firstOrNew(['store_id' => $store->id]);

            if ($page->exists && ! $this->isDefault($page, $storeData['name'], $storeData['description'])) {
                return;
            }

            $sections = SamplePageSections::storedForm($store, $storeData['page'], $categoryIds);

            $page->fill([
                'draft_sections' => $sections,
                'published_sections' => $sections,
                'published_at' => now(),
                'draft_saved_at' => now(),
                'draft_version' => $page->draft_version + 1,
            ])->save();

            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
        });
    }

    private function isDefault(StorePage $page, string $name, string $description): bool
    {
        return DefaultPage::matches($page->draft_sections, $name, $description)
            && DefaultPage::matches($page->published_sections, $name, $description);
    }
}
