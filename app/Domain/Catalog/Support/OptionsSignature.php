<?php

namespace App\Domain\Catalog\Support;

/**
 * Builds the canonical option signature of a variant (data-model.md §ProductVariant): the
 * attribute keys sorted, each pair lower-cased as `key:value`, joined by `|`. A product without
 * attributes is signed with an empty string.
 */
final class OptionsSignature
{
    /**
     * @param  array<string, string|int|float|bool>  $attributes
     */
    public static function from(array $attributes): string
    {
        $pairs = [];

        foreach ($attributes as $key => $value) {
            $pairs[mb_strtolower(trim((string) $key))] = mb_strtolower(trim((string) $value));
        }

        ksort($pairs, SORT_STRING);

        return implode('|', array_map(
            static fn (string $key, string $value): string => $key.':'.$value,
            array_keys($pairs),
            $pairs,
        ));
    }
}
