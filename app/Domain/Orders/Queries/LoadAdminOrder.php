<?php

namespace App\Domain\Orders\Queries;

use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Loads one order as the platform admin reads it (contracts/admin.md `AdminOrder`), with a number of
 * queries that doesn't grow with its history or its alerts.
 */
class LoadAdminOrder
{
    public function handle(Order $order): Order
    {
        return $order->load([
            'store.owner',
            ...Order::detailRelations(),
            ...Order::shareRelations(),
            'statusChanges.actor',
            'statusChanges.paymentEvent',
            'alerts' => fn (HasMany $alerts) => $alerts->oldest()->orderBy('id'),
            'alerts.order',
            'alerts.store',
            'alerts.resolver',
        ]);
    }
}
