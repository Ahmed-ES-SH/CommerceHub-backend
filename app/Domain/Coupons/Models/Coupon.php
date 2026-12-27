<?php

namespace App\Domain\Coupons\Models;

use App\Domain\Coupons\Data\Discount;
use App\Domain\Coupons\Enums\CouponRefusal;
use App\Domain\Coupons\Enums\CouponStatus;
use App\Domain\Coupons\Enums\CouponType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Carbon\CarbonInterface;
use Database\Factories\CouponFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A store coupon (data-model.md §Coupon). `used_count` changes only through consume/release.
 *
 * The date and limit rules are kept here twice, for one loaded coupon and as query scopes, and the
 * two must agree; so must status() and inStatus(). Both ends of the date window still work.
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
     * The time the dates are compared with: now, cut to whole seconds like the saved dates. Take it
     * once per check.
     */
    public static function clock(): CarbonInterface
    {
        return now()->startOfSecond();
    }

    /**
     * Why the coupon's switch or dates refuse it at this time, or null when neither does.
     */
    public function refusalAt(CarbonInterface $at): ?CouponRefusal
    {
        return match (true) {
            ! $this->is_active, ! $this->hasStarted($at) => CouponRefusal::NotValid,
            $this->hasExpired($at) => CouponRefusal::Expired,
            default => null,
        };
    }

    /**
     * Where the coupon stands at this time: the first that fits of off, expired, limit reached,
     * scheduled and active (contracts/vendor.md §The coupon).
     */
    public function status(CarbonInterface $at): CouponStatus
    {
        return match (true) {
            ! $this->is_active => CouponStatus::Off,
            $this->hasExpired($at) => CouponStatus::Expired,
            $this->hasReachedLimit($this->used_count) => CouponStatus::LimitReached,
            ! $this->hasStarted($at) => CouponStatus::Scheduled,
            default => CouponStatus::Active,
        };
    }

    public function hasStarted(CarbonInterface $at): bool
    {
        return $this->starts_at === null || $this->starts_at->lessThanOrEqualTo($at);
    }

    public function hasExpired(CarbonInterface $at): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThan($at);
    }

    /**
     * @param  int  $uses  the uses that count, which can be one less than `used_count`
     */
    public function hasReachedLimit(int $uses): bool
    {
        return $this->usage_limit !== null && $uses >= $this->usage_limit;
    }

    public function discount(): Discount
    {
        return new Discount($this->type, match ($this->type) {
            CouponType::Fixed => $this->amount_cents,
            CouponType::Percentage => $this->percent_bps,
        });
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * The orders that hold one of its uses: all but the expired ones.
     *
     * @return HasMany<Order, $this>
     */
    public function holdingOrders(): HasMany
    {
        return $this->orders()->whereNot('status', OrderStatus::Expired);
    }

    /**
     * The coupons whose status() is this at that time.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function inStatus(Builder $query, CouponStatus $status, CarbonInterface $at): void
    {
        if ($status === CouponStatus::Off) {
            $query->where('is_active', false);

            return;
        }

        $query->where('is_active', true);

        if ($status === CouponStatus::Expired) {
            $query->whereNot(fn (Builder $coupon) => $coupon->unexpired($at));

            return;
        }

        $query->unexpired($at);

        if ($status === CouponStatus::LimitReached) {
            $query->whereNot(fn (Builder $coupon) => $coupon->underLimit());

            return;
        }

        $query->underLimit();

        if ($status === CouponStatus::Scheduled) {
            $query->whereNot(fn (Builder $coupon) => $coupon->started($at));
        } else {
            $query->started($at);
        }
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function newestFirst(Builder $query): void
    {
        $query->latest()->orderByDesc('id');
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function started(Builder $query, CarbonInterface $at): void
    {
        $query->where(fn (Builder $window) => $window->whereNull('starts_at')->orWhere('starts_at', '<=', $at));
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unexpired(Builder $query, CarbonInterface $at): void
    {
        $query->where(fn (Builder $window) => $window->whereNull('expires_at')->orWhere('expires_at', '>=', $at));
    }

    /**
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function underLimit(Builder $query): void
    {
        $query->where(fn (Builder $limit) => $limit->whereNull('usage_limit')->orWhereColumn('used_count', '<', 'usage_limit'));
    }
}
