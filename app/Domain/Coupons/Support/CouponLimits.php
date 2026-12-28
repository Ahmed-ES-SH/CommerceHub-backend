<?php

namespace App\Domain\Coupons\Support;

/**
 * The largest values a coupon takes (data-model.md §Coupon).
 */
final class CouponLimits
{
    public const int MAX_AMOUNT_CENTS = 10_000_000_000;

    public const int MAX_PERCENT_BPS = 10_000;

    public const int MAX_USAGE_LIMIT = 1_000_000;
}
