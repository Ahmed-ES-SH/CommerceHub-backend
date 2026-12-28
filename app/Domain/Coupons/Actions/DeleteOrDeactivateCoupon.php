<?php

namespace App\Domain\Coupons\Actions;

use App\Domain\Coupons\Models\Coupon;
use Illuminate\Support\Facades\DB;

/**
 * Deletes a coupon that no order points to; any other is turned off instead, because its orders keep
 * referencing it (data-model.md §Coupon "Delete").
 */
class DeleteOrDeactivateCoupon
{
    /**
     * `FOR UPDATE` waits for a checkout that is making an order with the coupon, so that order is
     * seen; a checkout that comes later finds the coupon gone or off.
     *
     * @return Coupon|null the coupon that was turned off, or null when it was deleted
     */
    public function handle(Coupon $coupon): ?Coupon
    {
        return DB::transaction(function () use ($coupon): ?Coupon {
            $locked = Coupon::query()->lockForUpdate()->findOrFail($coupon->id);

            if ($locked->orders()->exists()) {
                $locked->update(['is_active' => false]);

                return $locked;
            }

            $locked->delete();

            return null;
        });
    }
}
