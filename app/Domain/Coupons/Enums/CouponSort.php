<?php

namespace App\Domain\Coupons\Enums;

/**
 * The sorts of the seller's coupon list (contracts/vendor.md §Coupon list).
 */
enum CouponSort: string
{
    case Used = 'used';
    case UsedDesc = 'used-desc';
    case Ends = 'ends';
    case EndsDesc = 'ends-desc';
}
