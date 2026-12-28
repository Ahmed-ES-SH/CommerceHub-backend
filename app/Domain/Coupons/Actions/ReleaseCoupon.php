<?php

namespace App\Domain\Coupons\Actions;

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Orders\Models\Order;
use RuntimeException;

/**
 * Gives back the use an unpaid order held (data-model.md §Coupon). A repeat would give back a second
 * use, so only the call that ends a pending order may ask, as ExpireOrder does.
 */
class ReleaseCoupon
{
    public function handle(Order $order): void
    {
        if ($order->coupon_id === null) {
            return;
        }

        $released = Coupon::query()->whereKey($order->coupon_id)->where('used_count', '>', 0)->decrement('used_count');

        // The count is already wrong, and failing here would keep the order's stock reserved.
        if ($released === 0) {
            report(new RuntimeException("Order {$order->number}: coupon {$order->coupon_id} had no use left to give back."));
        }
    }
}
