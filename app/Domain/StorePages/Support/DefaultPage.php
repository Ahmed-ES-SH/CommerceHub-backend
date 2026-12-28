<?php

namespace App\Domain\StorePages\Support;

use App\Domain\Stores\Support\StoreLimits;
use Illuminate\Support\Str;

/**
 * The page a new store starts with (data-model.md §StorePage): a hero with the store's name and
 * description, and a grid of all its products.
 */
final class DefaultPage
{
    /**
     * @return list<array{id: string, type: string, props: array<string, mixed>}>
     */
    public static function sections(string $name, string $description, string $locale = 'en'): array
    {
        return [
            [
                'id' => (string) Str::uuid(),
                'type' => 'hero',
                'props' => ['heading' => $name, 'subheading' => self::subheading($description)],
            ],
            [
                'id' => (string) Str::uuid(),
                'type' => 'product_grid',
                'props' => ['heading' => __('store_page.all_products', locale: $locale), 'show_filter' => true],
            ],
        ];
    }

    /**
     * Whether stored sections are still the English default page of this name and description: the
     * same types, order and texts. Section ids differ from page to page, and jsonb doesn't keep the
     * order of keys, so neither counts.
     *
     * @param  list<array{id: string, type: string, props: array<string, mixed>}>  $sections
     */
    public static function matches(array $sections, string $name, string $description): bool
    {
        return self::comparable($sections) === self::comparable(self::sections($name, $description));
    }

    /**
     * @param  list<array{id: string, type: string, props: array<string, mixed>}>  $sections
     * @return list<array{type: string, props: array<string, mixed>}>
     */
    private static function comparable(array $sections): array
    {
        return array_map(function (array $section): array {
            $props = $section['props'];
            ksort($props);

            return ['type' => $section['type'], 'props' => $props];
        }, $sections);
    }

    /**
     * The store description, cut to the section limit. The cut counts characters, not display width:
     * `Str::limit` would measure the width of Arabic text with diacritics and could leave more than
     * the limit behind.
     */
    private static function subheading(string $description): string
    {
        if (mb_strlen($description) <= StoreLimits::MAX_HERO_SUBHEADING_LENGTH) {
            return $description;
        }

        $cut = rtrim(mb_substr($description, 0, StoreLimits::MAX_HERO_SUBHEADING_LENGTH - 1));

        return $cut.'…';
    }
}
