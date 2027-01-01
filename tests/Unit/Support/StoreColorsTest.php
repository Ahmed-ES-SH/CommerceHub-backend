<?php

use App\Support\StoreColors;

/*
 * A store's colors in its emails (frontend DESIGN.md, Store colors): what is written on them can be read.
 */

it('measures the WCAG contrast of two colors', function (string $first, string $second, float $ratio) {
    expect(round(StoreColors::contrast($first, $second), 2))->toBe($ratio);
})->with([
    'black on white' => ['#000000', '#ffffff', 21.0],
    'either way round' => ['#ffffff', '#000000', 21.0],
    'a color on itself' => ['#c8461e', '#c8461e', 1.0],
    'the gray at the limit' => ['#767676', '#ffffff', 4.54],
]);

it('works out readable colors from the color a store saved', function (string $primary) {
    $colors = StoreColors::fromTheme(['primary_color' => $primary]);

    expect(StoreColors::contrast($colors->onFill, $colors->fill))->toBeGreaterThanOrEqual(4.5)
        ->and(StoreColors::contrast($colors->text, $colors->tint))->toBeGreaterThanOrEqual(4.5);
})->with([
    'dark' => ['#2e3a59'],
    'light' => ['#c9e4ca'],
    'yellow' => ['#ffff00'],
    'white' => ['#ffffff'],
    'black' => ['#000000'],
    // Neither white nor ink reaches 4.5:1 on it as it is.
    'a middle gray' => ['#7a7a7a'],
    'upper case' => ['#C8461E'],
]);

it('keeps a color that already carries text, and darkens one that carries none', function () {
    expect(StoreColors::fromTheme(['primary_color' => '#c8461e']))->fill->toBe('#c8461e')->onFill->toBe('#ffffff')
        ->and(StoreColors::fromTheme(['primary_color' => '#f4b6c2']))->fill->toBe('#f4b6c2')->onFill->toBe('#1b1a3a')
        ->and(StoreColors::fromTheme(['primary_color' => '#7a7a7a'])->fill)->not->toBe('#7a7a7a');
});

it('shows the four colors a sample store saved as they are', function () {
    expect(StoreColors::fromTheme(['primary_color' => '#f4b6c2', 'on_color' => '#4a1b28', 'text_color' => '#a8324e', 'tint_color' => '#fbe4e9']))
        ->fill->toBe('#f4b6c2')->onFill->toBe('#4a1b28')->text->toBe('#a8324e')->tint->toBe('#fbe4e9');
});

it('uses the site\'s neutral colors for a store without a color', function (?array $theme) {
    expect(StoreColors::fromTheme($theme))->fill->toBe('#1b1a3a')->onFill->toBe('#ffffff')->text->toBe('#1b1a3a')->tint->toBe('#eef0f5');
})->with([
    'no theme' => [null],
    'an empty theme' => [[]],
    'only a typeface' => [['font' => 'fredoka']],
    'not a color' => [['primary_color' => 'red; background: url(x)']],
]);
