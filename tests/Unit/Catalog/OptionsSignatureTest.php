<?php

use App\Domain\Catalog\Support\OptionsSignature;

/*
 * The canonical option signature of a variant (data-model.md §ProductVariant): the attribute
 * keys sorted, each pair lower-cased as `key:value`, joined by `|`. In-memory only: no
 * database, no app boot.
 */

describe('US3 ProductVariant.options_signature', function () {
    it('builds the canonical signature', function (array $attributes, string $signature) {
        expect(OptionsSignature::from($attributes))->toBe($signature);
    })->with([
        'simple product without attributes' => [[], ''],
        'single pair' => [['color' => 'Red'], 'color:red'],
        'keys sorted whatever the input order' => [['size' => 'M', 'material' => 'Cotton', 'color' => 'Red'], 'color:red|material:cotton|size:m'],
        'keys sorted after lower-casing' => [['Size' => 'M', 'color' => 'Red'], 'color:red|size:m'],
        'surrounding whitespace trimmed' => [[' Color ' => ' Red '], 'color:red'],
        'non-ASCII letters lower-cased' => [['Couleur' => 'ÉCRU'], 'couleur:écru'],
        'numeric values cast to strings' => [['size' => 42], 'size:42'],
    ]);
});
