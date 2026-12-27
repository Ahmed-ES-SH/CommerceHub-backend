<?php

namespace App\Domain\Coupons\Actions;

use App\Domain\Coupons\Data\CouponCheck;
use App\Domain\Coupons\Enums\CouponRefusal;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Coupons\Support\CouponCode;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Stores\Models\Store;

/**
 * Gives the store's coupon for a code, or the first reason that refuses it (data-model.md §Coupon
 * "Eligibility"). It only reads and locks nothing; ConsumeCoupon is what holds the limit.
 */
class CheckCouponEligibility
{
    /**
     * @param  string  $code  as CouponCode::read() gives it
     * @param  int  $subtotalCents  before the discount
     */
    public function handle(User $user, Store $store, string $code, int $subtotalCents): CouponCheck
    {
        $coupon = CouponCode::isWellFormed($code) ? $store->coupons()->where('code', $code)->first() : null;
        $refusal = $coupon === null ? CouponRefusal::NotValid : $coupon->refusalAt(Coupon::clock());

        if ($refusal === CouponRefusal::NotValid) {
            return new CouponCheck($code, null, $refusal);
        }

        return new CouponCheck($code, $coupon, $refusal ?? $this->shopperRefusal($user, $coupon, $subtotalCents));
    }

    /**
     * What depends on who buys and how much. The shopper's own unpaid order isn't a use, because
     * checkout reuses or replaces it.
     */
    private function shopperRefusal(User $user, Coupon $coupon, int $subtotalCents): ?CouponRefusal
    {
        // At most one order that isn't expired holds it (`orders_coupon_once_per_customer`).
        $holdingStatus = $user->orders()
            ->where('coupon_id', $coupon->id)
            ->whereNot('status', OrderStatus::Expired)
            ->value('status');
        $isHeldByUnpaidOrder = $holdingStatus === OrderStatus::PendingPayment;

        return match (true) {
            $holdingStatus !== null && ! $isHeldByUnpaidOrder => CouponRefusal::Used,
            $coupon->hasReachedLimit($coupon->used_count - (int) $isHeldByUnpaidOrder) => CouponRefusal::Limit,
            $subtotalCents < ($coupon->min_subtotal_cents ?? 0) => CouponRefusal::Minimum,
            default => null,
        };
    }
}
