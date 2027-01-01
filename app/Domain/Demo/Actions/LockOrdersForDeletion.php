<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Locks orders that are about to be deleted in the order payments lock them, so the two can't deadlock:
 * their Stripe events first, then the orders, each set by id. Runs in the caller's transaction.
 */
class LockOrdersForDeletion
{
    /**
     * @param  Builder<Order>  $orders
     * @return Collection<int, Order> as they are under the lock
     */
    public function handle(Builder $orders): Collection
    {
        $orderIds = $orders->pluck('id');

        PaymentEvent::query()->whereIn('order_id', $orderIds)->orderBy('id')->lockForUpdate()->pluck('id');

        return Order::query()->whereKey($orderIds)->orderBy('id')->lockForUpdate()->get();
    }
}
