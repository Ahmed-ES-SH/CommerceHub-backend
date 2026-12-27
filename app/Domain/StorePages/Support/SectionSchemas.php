<?php

namespace App\Domain\StorePages\Support;

use App\Domain\Stores\Support\StoreLimits;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The eight section types of a landing page (data-model.md §StorePage): the stored form of the sent
 * sections, and the rules that form has to pass. Which picks are allowed depends on the page being
 * saved, so they are checked there.
 */
final class SectionSchemas
{
    /** PostgreSQL stores neither a null character nor text that isn't valid UTF-8. */
    private const string STORABLE = 'regex:/\A[^\x{0}]*\z/u';

    /** Starts with exactly one `/`, with no backslash and no control character. */
    private const string LINK = 'regex:#\A/(?!/)[^\\\\\x{0}-\x{1F}\x{7F}-\x{9F}]*\z#u';

    /**
     * The sections as they would be stored: texts trimmed, and missing, blank and unknown props left
     * out. A wrong value is kept, for the rules to refuse.
     *
     * @return list<array{id: mixed, type: mixed, props: array<string, mixed>}>|null null when what was sent isn't a list
     */
    public static function storedForm(mixed $sections): ?array
    {
        if (! is_array($sections) || ! array_is_list($sections)) {
            return null;
        }

        return array_map(self::storedSection(...), $sections);
    }

    /**
     * @param  list<array{id: mixed, type: mixed, props: array<string, mixed>}>  $sections  in the stored form
     * @return array<string, list<mixed>>
     */
    public static function rules(array $sections): array
    {
        $ids = array_map(fn (array $section): ?string => is_string($section['id']) ? strtolower($section['id']) : null, $sections);
        $types = array_keys(self::schemas(''));
        $rules = [];

        foreach ($sections as $position => $section) {
            $at = "sections.{$position}";
            $rules["{$at}.id"] = ['bail', 'required', 'string', 'uuid', self::uniqueIdRule($ids, $position)];
            $rules["{$at}.type"] = ['bail', 'required', 'string', Rule::in($types)];

            foreach (self::propRules($section['type'], "{$at}.props") as $prop => $propRules) {
                $rules["{$at}.props.{$prop}"] = $propRules;
            }
        }

        return $rules;
    }

    /**
     * @return array{id: mixed, type: mixed, props: array<string, mixed>}
     */
    private static function storedSection(mixed $section): array
    {
        $section = is_array($section) ? $section : [];
        $type = $section['type'] ?? null;
        $props = is_array($section['props'] ?? null) ? $section['props'] : [];

        return ['id' => $section['id'] ?? null, 'type' => $type, 'props' => self::storedProps($type, $props)];
    }

    /**
     * @param  array<mixed>  $props
     * @return array<string, mixed>
     */
    private static function storedProps(mixed $type, array $props): array
    {
        $names = array_filter(array_keys(self::propRules($type, '')), fn (string $name): bool => ! str_contains($name, '.'));
        $stored = self::filled($props, $names);

        if ($type === 'product_grid') {
            $stored['show_filter'] ??= true;
        }

        if (! isset($stored['image_key'])) {
            unset($stored['image_side']);
        }

        if (is_array($stored['items'] ?? null)) {
            $stored['items'] = array_map(
                fn (mixed $faqItem): mixed => is_array($faqItem) ? self::filled($faqItem, array_keys(self::faqItemRules())) : $faqItem,
                $stored['items'],
            );
        }

        return $stored;
    }

    /**
     * The values sent under the given names, texts trimmed, without the missing, null and blank ones.
     *
     * @param  array<mixed>  $sent
     * @param  array<string>  $names
     * @return array<string, mixed>
     */
    private static function filled(array $sent, array $names): array
    {
        $filled = [];

        foreach ($names as $name) {
            $sentValue = $sent[$name] ?? null;
            $storedValue = is_string($sentValue) ? Str::trim($sentValue) : $sentValue;

            if ($storedValue !== null && $storedValue !== '') {
                $filled[$name] = $storedValue;
            }
        }

        return $filled;
    }

    /**
     * @return array<string, list<mixed>> empty for an unknown type
     */
    private static function propRules(mixed $type, string $path): array
    {
        return is_string($type) ? (self::schemas($path)[$type] ?? []) : [];
    }

    /**
     * @param  string  $path  where the props are, for the rules that name another prop
     * @return array<string, array<string, list<mixed>>> type => prop => rules
     */
    private static function schemas(string $path): array
    {
        return [
            'hero' => [
                'heading' => self::requiredTextRules(80),
                'subheading' => self::requiredTextRules(StoreLimits::MAX_HERO_SUBHEADING_LENGTH),
                ...self::buttonRules($path),
                'image_key' => self::photoKeyRules(),
            ],
            'featured_products' => [
                'heading' => self::requiredTextRules(60),
                ...self::idListRules('product_ids', 8),
            ],
            'product_grid' => [
                'heading' => self::requiredTextRules(60),
                'lede' => self::textRules(200),
                'show_filter' => ['boolean:strict'],
            ],
            'categories_grid' => [
                'heading' => self::textRules(120),
                ...self::idListRules('category_ids', 12),
            ],
            'banner' => [
                'text' => self::requiredTextRules(200),
                ...self::buttonRules($path),
            ],
            'text_image' => [
                'heading' => self::textRules(120),
                'body' => self::requiredTextRules(2000),
                'image_key' => self::photoKeyRules(),
                'image_side' => ['in:left,right'],
            ],
            'faq' => [
                'heading' => self::textRules(120),
                'items' => ['bail', 'required', 'array', 'list', 'max:20'],
                'items.*' => ['bail', 'required', 'array'],
                ...Arr::prependKeysWith(self::faqItemRules(), 'items.*.'),
            ],
            'newsletter_cta' => [
                'heading' => self::requiredTextRules(60),
                'body' => self::requiredTextRules(240),
                'button_label' => self::requiredTextRules(30),
            ],
        ];
    }

    /** @return array<string, list<mixed>> */
    private static function faqItemRules(): array
    {
        return ['question' => self::requiredTextRules(200), 'answer' => self::requiredTextRules(1000)];
    }

    /**
     * A button's label and link come together.
     *
     * @return array<string, list<mixed>>
     */
    private static function buttonRules(string $path): array
    {
        return [
            'cta_label' => ["required_with:{$path}.cta_href", ...self::textRules(40)],
            'cta_href' => ["required_with:{$path}.cta_label", ...self::textRules(500), self::LINK],
        ];
    }

    /**
     * Lengths are counted in Unicode code points.
     *
     * @return list<string>
     */
    private static function textRules(int $maxLength): array
    {
        return ['bail', 'string', self::STORABLE, "max:{$maxLength}"];
    }

    /** @return list<string> */
    private static function requiredTextRules(int $maxLength): array
    {
        return ['required', ...self::textRules($maxLength)];
    }

    /** @return list<string> */
    private static function photoKeyRules(): array
    {
        return ['bail', 'string', self::STORABLE];
    }

    /** @return array<string, list<string>> */
    private static function idListRules(string $name, int $maxCount): array
    {
        return [
            $name => ['bail', 'required', 'array', 'list', "max:{$maxCount}"],
            "{$name}.*" => ['bail', 'required', 'integer:strict', 'min:1', 'distinct:strict'],
        ];
    }

    /**
     * Refuses an id that an earlier section has, ignoring case. Laravel's `distinct:ignore_case`
     * would fail with a server error on an id that was sent as a list.
     *
     * @param  list<?string>  $ids  every section's id in lower case
     */
    private static function uniqueIdRule(array $ids, int $position): Closure
    {
        return function (string $attribute, string $value, Closure $fail) use ($ids, $position): void {
            if (array_search(strtolower($value), $ids, true) !== $position) {
                $fail('validation.distinct')->translate();
            }
        };
    }
}
