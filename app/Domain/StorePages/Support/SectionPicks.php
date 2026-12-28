<?php

namespace App\Domain\StorePages\Support;

use Illuminate\Support\Collection;

/**
 * What a list of sections picks: product ids, category ids and photo keys. Stored sections may be
 * old or malformed, so anything that isn't a well-formed pick is skipped and never an error.
 */
final readonly class SectionPicks
{
    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $categoryIds
     * @param  list<string>  $imageKeys
     */
    private function __construct(
        public array $productIds,
        public array $categoryIds,
        public array $imageKeys,
    ) {}

    /** @param  array<mixed>  $sections */
    public static function fromSections(array $sections): self
    {
        return new self(
            self::ids(self::propValues($sections, ['featured_products'], 'product_ids')),
            self::ids(self::propValues($sections, ['categories_grid'], 'category_ids')),
            self::propValues($sections, ['hero', 'text_image'], 'image_key')
                ->filter(fn (mixed $key): bool => is_string($key))
                ->unique()->values()->all(),
        );
    }

    /**
     * One prop of every section of the given types.
     *
     * @param  array<mixed>  $sections
     * @param  list<string>  $types
     * @return Collection<int, mixed>
     */
    private static function propValues(array $sections, array $types, string $prop): Collection
    {
        return collect($sections)
            ->filter(fn (mixed $section): bool => is_array($section)
                && in_array($section['type'] ?? null, $types, true)
                && is_array($section['props'] ?? null))
            ->map(fn (array $section): mixed => $section['props'][$prop] ?? null)
            ->values();
    }

    /**
     * @param  Collection<int, mixed>  $lists
     * @return list<int>
     */
    private static function ids(Collection $lists): array
    {
        return $lists->flatMap(fn (mixed $list): array => is_array($list) ? array_values($list) : [])
            ->filter(fn (mixed $id): bool => is_int($id))
            ->unique()->values()->all();
    }
}
