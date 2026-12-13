<?php

use App\Domain\Catalog\Support\OptionNames;

/*
 * The option names of a product's variants (data-model.md §Product): the attribute keys trimmed
 * and lower-cased, so two names that differ only in case or surrounding spaces are one name.
 * In-memory only: no database, no app boot.
 */

describe('US3 Product option names', function () {
    it('normalises the option names of one variant', function (array $attributes, array $names) {
        expect(OptionNames::from($attributes))->toBe($names);
    })->with([
        'variant without attributes' => [[], []],
        'single name' => [['Color' => 'Red'], ['color']],
        'names lower-cased' => [['Size' => 'S', 'COLOR' => 'Red'], ['size', 'color']],
        'surrounding whitespace trimmed' => [[' Size ' => 'S'], ['size']],
        'only the key is the name' => [['Size' => 'S'], ['size']],
    ]);

    it('counts the option names of several variants together', function () {
        expect(OptionNames::across([
            ['Size' => 'S'],
            ['Color' => 'Red'],
            [' size' => 'M'],
        ]))->toBe(['size', 'color']);
    });

    it('compares option name sets whatever their order', function (array $attributes, array $otherAttributes, bool $same) {
        expect(OptionNames::sameSet($attributes, $otherAttributes))->toBe($same);
    })->with([
        'the same names' => [['Size' => 'S'], ['Size' => 'S'], true],
        'the same names in another order' => [['Size' => 'S', 'Color' => 'Red'], ['Color' => 'Red', 'Size' => 'S'], true],
        'the same names with another value' => [['Size' => 'S'], ['Size' => 'M'], true],
        'the same names in another case' => [['Size' => 'S'], ['size' => 'S'], true],
        'no names at all' => [[], [], true],
        'one name more' => [['Size' => 'S'], ['Size' => 'S', 'Color' => 'Red'], false],
        'another name' => [['Size' => 'S'], ['Color' => 'Red'], false],
    ]);

    it('exceeds the limit only above three names', function () {
        expect(OptionNames::exceedLimit([
            ['Size' => 'S'],
            ['Color' => 'Red'],
            ['Material' => 'Cotton'],
        ]))->toBeFalse()
            ->and(OptionNames::exceedLimit([
                ['Size' => 'S'],
                ['Color' => 'Red'],
                ['Material' => 'Cotton'],
                ['Style' => 'Classic'],
            ]))->toBeTrue();
    });
});
