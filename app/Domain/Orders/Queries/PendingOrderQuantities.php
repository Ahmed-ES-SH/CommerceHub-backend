<?php

namespace App\Domain\Orders\Queries;

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;

/**
 * Units a shopper's own pending orders hold. A new checkout replaces the pending order of that
 * store and frees them first (FR-023), so to this shopper they are still available.
 */
class PendingOrderQuantities
{
    /**
     * @return array<int, int> variant id => units
     */
    public function handle(User $user): array
    {
        return OrderItem::query()
            ->whereIn('order_id', Order::query()
                ->select('id')
                ->where('user_id', $user->id)
                ->where('status', OrderStatus::PendingPayment))
            ->pluck('quantity', 'variant_id')
            ->all();
    }
}
