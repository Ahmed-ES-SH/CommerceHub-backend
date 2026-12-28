<?php

namespace App\Http\Resources;

use App\Domain\Coupons\Data\CouponPreview;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A coupon at checkout (contracts/vendor.md `CouponPreview`). `totals` and `min_subtotal_cents` are
 * sent only for the kinds that have them.
 *
 * @mixin CouponPreview
 */
class CouponPreviewResource extends JsonResource
{
    public function __construct(CouponPreview $preview, private readonly CarbonInterface $at)
    {
        parent::__construct($preview);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'coupon' => CouponResource::make($this->resource->coupon, $this->at),
            'kind' => $this->resource->kind->value,
            'totals' => $this->when($this->resource->totals !== null, $this->resource->totals),
            'min_subtotal_cents' => $this->when($this->resource->minSubtotalCents !== null, $this->resource->minSubtotalCents),
        ];
    }
}
