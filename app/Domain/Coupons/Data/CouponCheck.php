<?php

namespace App\Domain\Coupons\Data;

use App\Domain\Coupons\Enums\CouponRefusal;
use App\Domain\Coupons\Models\Coupon;

/**
 * What checkout makes of a code for one shopper's cart.
 */
final readonly class CouponCheck
{
    /**
     * @param  string  $code  as CouponCode::read() gives it
     * @param  Coupon|null  $coupon  null exactly when the code is not valid, so nothing about a hidden or
     *                               scheduled coupon can be told
     * @param  CouponRefusal|null  $refusal  null when the coupon applies
     */
    public function __construct(
        public string $code,
        public ?Coupon $coupon,
        public ?CouponRefusal $refusal,
    ) {}

    public function appliedCoupon(): ?Coupon
    {
        return $this->refusal === null ? $this->coupon : null;
    }
}
