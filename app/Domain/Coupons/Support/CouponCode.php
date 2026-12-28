<?php

namespace App\Domain\Coupons\Support;

use Illuminate\Support\Str;

/**
 * How a coupon code is read and written (contracts/customer.md §Coupons at checkout).
 */
final class CouponCode
{
    /**
     * The code without outer spaces and in capitals, or null when none was sent. Bytes that aren't
     * text become `?`, so a broken code can still be answered and is refused. Only ASCII letters are
     * capitalised: another letter must not turn into one that a code may hold.
     */
    public static function read(mixed $input): ?string
    {
        $code = is_string($input) ? strtoupper(Str::trim(mb_scrub($input))) : '';

        return $code === '' ? null : $code;
    }

    /**
     * Whether a code as read() gives it could be a coupon's (data-model.md `Coupon.code`).
     */
    public static function isWellFormed(string $code): bool
    {
        return preg_match('/^[A-Z0-9_-]{3,40}\z/', $code) === 1;
    }
}
