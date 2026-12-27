<?php

namespace App\Domain\Coupons\Enums;

/**
 * Where a coupon stands at one moment (contracts/vendor.md §The coupon). It is never stored; see
 * Coupon::status().
 */
enum CouponStatus: string
{
    case Active = 'active';
    case Scheduled = 'scheduled';
    case LimitReached = 'limit_reached';
    case Expired = 'expired';
    case Off = 'off';
}
