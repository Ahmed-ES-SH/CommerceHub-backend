<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Coupons\Actions\SaveCoupon;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Demo\Data\DemoRestoration;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Adds the sample coupons, their dates counted from today.
 */
class SeedDemoCoupons
{
    public function __construct(private readonly SaveCoupon $saveCoupon) {}

    /**
     * @param  list<array<string, mixed>>  $coupons  as in the data file
     * @return Collection<string, Coupon> by code
     */
    public function handle(DemoRestoration $demo, array $coupons): Collection
    {
        return collect($coupons)->map(function (array $terms, int $position) use ($demo): Coupon {
            $coupon = $this->saveCoupon->create($demo->store, [
                ...Arr::except($terms, ['starts_in_days', 'ends_in_days']),
                'starts_at' => $demo->now->addDays($terms['starts_in_days']),
                'expires_at' => $demo->now->addDays($terms['ends_in_days']),
                'is_active' => true,
            ]);
            $addedAt = $demo->stockedAt()->addMinutes($position);
            $coupon->forceFill(['created_at' => $addedAt, 'updated_at' => $addedAt])->save();

            return $coupon;
        })->keyBy('code');
    }
}
