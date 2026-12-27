<?php

namespace App\Domain\Coupons\Data;

use App\Domain\Coupons\Enums\CouponSort;
use App\Domain\Coupons\Enums\CouponStatus;

/**
 * What the seller asked of the coupon list; a null was not asked for.
 */
final readonly class CouponFilters
{
    public function __construct(
        public ?string $search,
        public ?CouponStatus $status,
        public ?CouponSort $sort,
    ) {}
}
