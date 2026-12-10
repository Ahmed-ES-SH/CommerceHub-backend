<?php

use App\Support\Money;

describe('NFR-DATA-4 Money::roundHalfUp', function () {
    it('rounds a fraction to the nearest cent, with .5 going up', function (int $numerator, int $denominator, int $expected) {
        expect(Money::roundHalfUp($numerator, $denominator))->toBe($expected);
    })->with([
        'exactly half rounds up' => [15, 10, 2],
        'just below half rounds down' => [14, 10, 1],
        'just above half rounds up' => [16, 10, 2],
        'exact division' => [12000, 10000, 1],
        'zero' => [0, 10000, 0],
        'tax on a large subtotal' => [999_999_999_999 * 1400, 10000, 140_000_000_000],
        'tax on a large subtotal, below half' => [999_999_999_996 * 1400, 10000, 139_999_999_999],
    ]);

    it('rejects a non-positive denominator', function () {
        Money::roundHalfUp(100, 0);
    })->throws(InvalidArgumentException::class);
});
