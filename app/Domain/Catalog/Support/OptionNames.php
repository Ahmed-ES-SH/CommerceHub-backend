<?php

namespace App\Domain\Catalog\Support;

/**
 * The option names (attribute keys) of variants, normalised the way the options signature
 * normalises them: trimmed and lower-cased, so two names that differ only in case or surrounding
 * spaces are the same name.
 */
final class OptionNames
{
    /**
     * One name the way names are compared.
     */
    public static function normalize(string $name): string
    {
        return mb_strtolower(trim($name));
    }

    /**
     * The option names of one variant's attributes.
     *
     * @param  array<string, mixed>  $attributes
     * @return list<string>
     */
    public static function from(array $attributes): array
    {
        $names = [];

        foreach (array_keys($attributes) as $key) {
            $name = self::normalize((string) $key);

            if (! in_array($name, $names, true)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * The distinct option names of several variants together.
     *
     * @param  iterable<array<string, mixed>>  $attributeSets
     * @return list<string>
     */
    public static function across(iterable $attributeSets): array
    {
        $names = [];

        foreach ($attributeSets as $attributes) {
            foreach (self::from($attributes) as $name) {
                if (! in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * Whether two attribute sets carry the same option names, whatever their order.
     *
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $otherAttributes
     */
    public static function sameSet(array $attributes, array $otherAttributes): bool
    {
        $names = self::from($attributes);
        $otherNames = self::from($otherAttributes);

        sort($names);
        sort($otherNames);

        return $names === $otherNames;
    }

    /**
     * Whether the option names of several variants together exceed the limit of one product.
     *
     * @param  iterable<array<string, mixed>>  $attributeSets
     */
    public static function exceedLimit(iterable $attributeSets): bool
    {
        return count(self::across($attributeSets)) > CatalogLimits::MAX_OPTION_NAMES;
    }
}
