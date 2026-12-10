<?php

namespace App\Domain\Coupons\Enums;

/**
 * How a coupon discounts (`data-model.md` `Coupon.type`): a fixed amount or a percentage in basis points.
 */
enum CouponType: string
{
    case Fixed = 'fixed';
    case Percentage = 'percentage';
}
