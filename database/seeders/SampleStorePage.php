<?php

namespace Database\Seeders;

use App\Domain\Catalog\Models\Product;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\StorePages\Support\DefaultPage;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Gives a sample store the landing page of its data file. There, products and categories are named
 * by slug (`product_slugs`, `category_slugs`), because their ids differ from database to database.
 * Only a missing page or the default one is replaced, so a page its owner changed stays.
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

            $sections = $this->storedSections($store, $storeData['page'], $categoryIds);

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

    /**
     * @param  list<array{type: string, props: array<string, mixed>}>  $sections
     * @param  Collection<string, int>  $categoryIds
     * @return list<array{id: string, type: string, props: array<string, mixed>}>
     */
    private function storedSections(Store $store, array $sections, Collection $categoryIds): array
    {
        $idsByKind = [
            'product' => Product::query()->where('store_id', $store->id)->pluck('id', 'slug'),
            'category' => $categoryIds,
        ];

        return array_map(fn (array $section): array => [
            'id' => (string) Str::uuid(),
            'type' => $section['type'],
            'props' => $this->withIds($section['props'], $idsByKind, $store),
        ], $sections);
    }

    /**
     * @param  array<string, mixed>  $props
     * @param  array<string, Collection<string, int>>  $idsByKind  ids by slug, for each kind of pick
     * @return array<string, mixed>
     */
    private function withIds(array $props, array $idsByKind, Store $store): array
    {
        foreach ($idsByKind as $kind => $idsBySlug) {
            if (! isset($props["{$kind}_slugs"])) {
                continue;
            }

            $props["{$kind}_ids"] = array_map(
                fn (string $slug): int => $idsBySlug->get($slug) ?? throw new RuntimeException(
                    "The {$kind} [{$slug}] on the page of [{$store->slug}] does not exist.",
                ),
                $props["{$kind}_slugs"],
            );
            unset($props["{$kind}_slugs"]);
        }

        return $props;
    }
}
