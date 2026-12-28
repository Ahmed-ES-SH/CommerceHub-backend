<?php

namespace App\Domain\Coupons\Data;

use App\Domain\Coupons\Enums\CouponType;

/**
 * What a coupon takes off. It isn't tied to a saved coupon, so any rule can be priced.
 */
final readonly class Discount
{
    /**
     * @param  int  $value  cents for a fixed discount, basis points for a percentage
     */
    public function __construct(
        public CouponType $type,
        public int $value,
    ) {}
}
