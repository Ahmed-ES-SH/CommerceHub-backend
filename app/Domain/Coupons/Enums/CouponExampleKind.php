<?php

namespace App\Domain\Coupons\Enums;

/**
 * What the example cart of a coupon could show (contracts/vendor.md §The example cart).
 */
enum CouponExampleKind: string
{
    case Cart = 'cart';
    case OrderBelowMinimum = 'order_below_minimum';
    case NoProducts = 'no_products';
    case BelowMinimum = 'below_minimum';
}
