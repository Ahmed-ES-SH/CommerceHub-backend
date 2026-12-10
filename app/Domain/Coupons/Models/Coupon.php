<?php

namespace App\Domain\Coupons\Models;

use App\Domain\Coupons\Enums\CouponType;
use App\Domain\Stores\Models\Store;
use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A store coupon (data-model.md §Coupon). `used_count` changes only through consume/release.
 */
#[UseFactory(CouponFactory::class)]
#[Fillable([
    'store_id', 'code', 'type', 'amount_cents', 'percent_bps', 'min_subtotal_cents', 'starts_at',
    'expires_at', 'usage_limit', 'is_active',
])]
class Coupon extends Model
{
    /** @use HasFactory<CouponFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => CouponType::class,
            'amount_cents' => 'integer',
            'percent_bps' => 'integer',
            'min_subtotal_cents' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'usage_limit' => 'integer',
            'used_count' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
