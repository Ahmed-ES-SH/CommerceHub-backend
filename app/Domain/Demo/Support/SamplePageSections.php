<?php

namespace App\Domain\Demo\Support;

use App\Domain\Catalog\Models\Product;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Turns the sections of a sample store's page into their stored form. A data file names picked
 * products and categories by slug (`product_slugs`, `category_slugs`), because their ids differ
 * from database to database.
 */
final class SamplePageSections
{
    /**
     * @param  list<array{type: string, props: array<string, mixed>}>  $sections
     * @param  Collection<string, int>  $categoryIds  by slug
     * @return list<array{id: string, type: string, props: array<string, mixed>}>
     *
     * @throws RuntimeException when a pick does not exist
     */
    public static function storedForm(Store $store, array $sections, Collection $categoryIds): array
    {
        $idsByKind = [
            'product' => Product::query()->where('store_id', $store->id)->pluck('id', 'slug'),
            'category' => $categoryIds,
        ];

        return array_map(fn (array $section): array => [
            'id' => (string) Str::uuid(),
            'type' => $section['type'],
            'props' => self::withIds($section['props'], $idsByKind, $store),
        ], $sections);
    }

    /**
     * @param  array<string, mixed>  $props
     * @param  array<string, Collection<string, int>>  $idsByKind  ids by slug, for each kind of pick
     * @return array<string, mixed>
     */
    private static function withIds(array $props, array $idsByKind, Store $store): array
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
