<?php

namespace App\Domain\Coupons\Actions;

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Orders\Models\Order;
use RuntimeException;

/**
 * Gives back the use an order held (data-model.md §Coupon). A repeat would give back a second use, so
 * only two may ask: the call that ends a pending order, as ExpireOrder does, and the demo reset as it
 * deletes an order that still holds its use.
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
