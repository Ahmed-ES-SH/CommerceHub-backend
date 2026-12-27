<?php

namespace App\Http\Resources;

use App\Domain\Coupons\Models\Coupon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/**
 * One coupon, with when it was last used (contracts/vendor.md §One coupon).
 *
 * @mixin Coupon
 */
class CouponDetailResource extends CouponResource
{
    public function __construct(Coupon $coupon, CarbonInterface $at, private readonly ?CarbonInterface $lastUsedAt)
    {
        parent::__construct($coupon, $at);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'last_used_at' => $this->lastUsedAt?->toIso8601String(),
        ];
    }
}
