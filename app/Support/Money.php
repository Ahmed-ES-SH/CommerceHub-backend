<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Integer-cents arithmetic (research R10). Amounts never pass through floats.
 */
final class Money
{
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
}
