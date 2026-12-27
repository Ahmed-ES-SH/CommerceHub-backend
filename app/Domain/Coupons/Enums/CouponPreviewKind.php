<?php

namespace App\Domain\Coupons\Enums;

/**
 * What the coupon list's checkout preview shows (contracts/vendor.md `CouponPreview`).
 */
enum CouponPreviewKind: string
{
    case Order = 'order';
    case Example = 'example';
    case NoProducts = 'no_products';
    case BelowMinimum = 'below_minimum';
}
