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

describe('FR-EM-1 Money::format', function () {
    it('writes an amount with Western digits in both languages', function (int $minorUnits, string $currency, string $english, string $arabic) {
        expect(Money::format($minorUnits, $currency, 'en'))->toBe($english)
            ->and(Money::format($minorUnits, $currency, 'ar'))->toBe($arabic);
    })->with([
        'dollars' => [11304, 'USD', '$113.04', '113.04 US$'],
        'thousands and single cents' => [123456709, 'usd', '$1,234,567.09', '1,234,567.09 US$'],
        'under a dollar' => [5, 'USD', '$0.05', '0.05 US$'],
        'another currency goes by its code' => [7226, 'eur', 'EUR 72.26', '72.26 EUR'],
        'a currency without a fraction' => [7226, 'jpy', 'JPY 7,226', '7,226 JPY'],
        'a currency in thousandths' => [72260, 'kwd', 'KWD 72.260', '72.260 KWD'],
        'one without a fraction that Stripe counts in hundredths' => [7200, 'ugx', 'UGX 72.00', '72.00 UGX'],
    ]);
});
