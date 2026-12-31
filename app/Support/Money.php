<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Integer-cents arithmetic (research R10). Amounts never pass through floats.
 */
final class Money
{
    /**
     * Currencies whose amounts Stripe counts in whole units, not in hundredths. ISK and UGX have no
     * fraction either, but Stripe still counts them in hundredths.
     */
    private const array WholeUnitCurrencies = ['BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA', 'PYG', 'RWF', 'VND', 'VUV', 'XAF', 'XOF', 'XPF'];

    /**
     * Currencies whose amounts Stripe counts in thousandths.
     */
    private const array ThousandthCurrencies = ['BHD', 'JOD', 'KWD', 'OMR', 'TND'];

    /**
     * Divides two non-negative integers and rounds half up, e.g. tax = roundHalfUp(taxable × bps, 10000).
     */
    public static function roundHalfUp(int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            throw new InvalidArgumentException('The denominator must be positive.');
        }

        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }

    /**
     * An amount for people to read: $1,234.50 in English and 1,234.50 US$ in Arabic, always with Western
     * digits. A currency other than USD goes by its code.
     *
     * @param  int  $minorUnits  cents, or what Stripe counts in this currency
     */
    public static function format(int $minorUnits, string $currency, string $locale): string
    {
        $currency = strtoupper($currency);
        $decimals = match (true) {
            in_array($currency, self::WholeUnitCurrencies, true) => 0,
            in_array($currency, self::ThousandthCurrencies, true) => 3,
            default => 2,
        };
        $unit = 10 ** $decimals;
        $fraction = $decimals === 0 ? '' : '.'.str_pad((string) ($minorUnits % $unit), $decimals, '0', STR_PAD_LEFT);
        $amount = number_format(intdiv($minorUnits, $unit)).$fraction;

        return match (true) {
            $locale === 'ar' => $amount.' '.($currency === 'USD' ? 'US$' : $currency),
            $currency === 'USD' => '$'.$amount,
            default => "{$currency} {$amount}",
        };
    }
}
