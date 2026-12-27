<?php

namespace App\Http\Resources;

use App\Domain\Coupons\Models\Coupon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A coupon as its seller sees it (contracts/vendor.md `Coupon`).
 *
 * @mixin Coupon
 */
class CouponResource extends JsonResource
{
    /**
     * @param  CarbonInterface  $at  the moment the status is worked out for, Coupon::clock()
     */
    public function __construct(Coupon $coupon, protected readonly CarbonInterface $at)
    {
        parent::__construct($coupon);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'type' => $this->type->value,
            'amount_cents' => $this->amount_cents,
            'percent_bps' => $this->percent_bps,
            'min_subtotal_cents' => $this->min_subtotal_cents,
            'starts_at' => $this->starts_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'usage_limit' => $this->usage_limit,
            'used_count' => $this->used_count,
            'is_active' => $this->is_active,
            'status' => $this->status($this->at)->value,
        ];
    }
}
