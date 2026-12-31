<?php

namespace App\Support;

use Closure;

/**
 * A store's four colors (frontend DESIGN.md, Store colors), by the rules of the site's storeColors.ts:
 * a store saves its color, and the other three follow from it unless it saved them too. A color worked
 * out here has a WCAG contrast of at least 4.5:1 with what it is written on. Shades are mixed in sRGB,
 * so they can differ slightly from the site's.
 */
final readonly class StoreColors
{
    private const string Ink = '#1b1a3a';

    private const string White = '#ffffff';

    private const string Pavement = '#eef0f5';

    private const float ReadableContrast = 4.5;

    private const float TintShare = 0.18;

    private function __construct(
        public string $fill,
        public string $onFill,
        public string $text,
        public string $tint,
    ) {}

    /**
     * @param  array<string, mixed>|null  $theme  the `stores.theme` column
     */
    public static function fromTheme(?array $theme): self
    {
        $primary = self::hex($theme['primary_color'] ?? null);

        if ($primary === null) {
            return new self(self::Ink, self::White, self::Ink, self::Pavement);
        }

        $onFill = self::hex($theme['on_color'] ?? null);
        $text = self::hex($theme['text_color'] ?? null);
        $tint = self::hex($theme['tint_color'] ?? null);

        // Saved colors are shown as they are.
        if ($onFill !== null && $text !== null && $tint !== null) {
            return new self($primary, $onFill, $text, $tint);
        }

        // Some middle shades carry neither white nor ink, so they are darkened until one can be read.
        $fill = self::darkenUntil($primary, fn (string $shade): bool => self::isReadable(self::White, $shade) || self::isReadable(self::Ink, $shade));
        $tint ??= self::mix($fill, self::White, self::TintShare);

        return new self(
            $fill,
            $onFill ?? (self::isReadable(self::White, $fill) ? self::White : self::Ink),
            $text ?? self::darkenUntil($fill, fn (string $shade): bool => self::isReadable($shade, $tint)),
            $tint,
        );
    }

    /**
     * The WCAG contrast ratio of two `#rrggbb` colors, from 1 to 21.
     */
    public static function contrast(string $first, string $second): float
    {
        $luminances = [self::luminance($first), self::luminance($second)];

        return (max($luminances) + 0.05) / (min($luminances) + 0.05);
    }

    private static function isReadable(string $text, string $background): bool
    {
        return self::contrast($text, $background) >= self::ReadableContrast;
    }

    private static function hex(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^#[0-9a-f]{6}$/i', $value) === 1 ? strtolower($value) : null;
    }

    private static function luminance(string $color): float
    {
        [$red, $green, $blue] = array_map(function (int $channel): float {
            $share = $channel / 255;

            return $share <= 0.04045 ? $share / 12.92 : (($share + 0.055) / 1.055) ** 2.4;
        }, self::channels($color));

        return 0.2126 * $red + 0.7152 * $green + 0.0722 * $blue;
    }

    /**
     * @return array{int, int, int}
     */
    private static function channels(string $color): array
    {
        return sscanf($color, '#%02x%02x%02x');
    }

    private static function mix(string $first, string $second, float $firstShare): string
    {
        return vsprintf('#%02x%02x%02x', array_map(
            fn (int $channel, int $other): int => (int) round($channel * $firstShare + $other * (1 - $firstShare)),
            self::channels($first),
            self::channels($second),
        ));
    }

    /**
     * @param  Closure(string): bool  $isEnough
     */
    private static function darkenUntil(string $color, Closure $isEnough): string
    {
        for ($percent = 100; $percent > 0; $percent -= 2) {
            $shade = self::mix($color, '#000000', $percent / 100);

            if ($isEnough($shade)) {
                return $shade;
            }
        }

        return '#000000';
    }
}
