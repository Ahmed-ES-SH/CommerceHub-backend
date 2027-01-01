<?php

namespace App\Domain\Demo\Queries;

use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * The orders the demo reset deletes. Nothing outside these two sets is ever deleted by it.
 */
class DemoResetOrders
{
    /**
     * @return Builder<Order>
     */
    public function all(): Builder
    {
        return Order::query()->where(fn (Builder $query) => $query
            ->whereIn('id', $this->ofDemoStore()->select('id'))
            ->orWhereIn('id', $this->ofDemoLoginsInSampleStores()->select('id')));
    }

    /**
     * Every order of the demo store, whoever placed it.
     *
     * @return Builder<Order>
     */
    public function ofDemoStore(): Builder
    {
        return Order::query()->whereRelation('store', 'is_demo', true);
    }

    /**
     * What a demo login ordered in a sample store: a store of a seeded owner that is not the demo store.
     * A real seller's store keeps its orders, or that seller's balance would change.
     *
     * @return Builder<Order>
     */
    public function ofDemoLoginsInSampleStores(): Builder
    {
        return Order::query()
            ->whereHas('user', fn (Builder $buyer) => $buyer->whereNotNull('demo_role'))
            ->whereHas('store', fn (Builder $store) => $store->where('is_demo', false)->whereRelation('owner', 'is_demo', true));
    }
}
