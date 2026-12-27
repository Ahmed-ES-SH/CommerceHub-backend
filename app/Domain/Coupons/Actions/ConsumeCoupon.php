<?php

namespace App\Domain\Coupons\Actions;

use App\Domain\Checkout\Exceptions\CheckoutInProgress;
use App\Domain\Coupons\Enums\CouponRefusal;
use App\Domain\Coupons\Exceptions\CouponRefused;
use App\Domain\Coupons\Models\Coupon;
use App\Support\ApiException;
use Carbon\CarbonInterface;

/**
 * Takes one use of a coupon for a new order, inside the order's transaction. The conditions are part
 * of the UPDATE itself, so parallel checkouts never pass the limit.
 */
class ConsumeCoupon
{
    /**
     * @throws CouponRefused when the coupon can no longer be used
     * @throws CheckoutInProgress when it refused the use and can be used again by now
     */
    public function handle(Coupon $coupon): void
    {
        $now = Coupon::clock();
        $taken = Coupon::query()
            ->whereKey($coupon->id)
            ->where('is_active', true)
            ->started($now)
            ->unexpired($now)
            ->underLimit()
            ->increment('used_count');

        if ($taken === 0) {
            throw $this->refusal($coupon, $now);
        }
    }

    /**
     * Reads the coupon again to say why. When nothing is wrong with it any more, for example because
     * another order has just given a use back, trying again works.
     */
    private function refusal(Coupon $coupon, CarbonInterface $now): ApiException
    {
        // It can't have been deleted: the new order's foreign key holds it.
        $current = $coupon->refresh();
        $reason = $current->refusalAt($now)
            ?? ($current->hasReachedLimit($current->used_count) ? CouponRefusal::Limit : null);

        return $reason === null ? new CheckoutInProgress : new CouponRefused($reason);
    }
}
