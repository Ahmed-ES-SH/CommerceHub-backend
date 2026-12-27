<?php

namespace App\Domain\Coupons\Data;

use App\Domain\Coupons\Enums\CouponPreviewKind;
use App\Domain\Coupons\Models\Coupon;

/**
 * One coupon as shoppers meet it at checkout (contracts/vendor.md `CouponPreview`).
 */
final readonly class CouponPreview
{
    /**
     * @param  array{subtotal_cents: int, discount_cents: int, shipping_cents: int, tax_cents: int, grand_total_cents: int}|null  $totals  only for an order or an example cart
     * @param  int|null  $minSubtotalCents  only when the products can't reach the minimum
     */
    public function __construct(
        public Coupon $coupon,
        public CouponPreviewKind $kind,
        public ?array $totals = null,
        public ?int $minSubtotalCents = null,
    ) {}
}
