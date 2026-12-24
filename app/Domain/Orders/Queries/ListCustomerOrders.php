<?php

namespace App\Domain\Orders\Queries;

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderGroup;
use App\Domain\Orders\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * The shopper's order list with its counts and totals (contracts/customer.md §Order list). The list
 * and the counts use the same search and the same group conditions, so they always agree.
 */
class ListCustomerOrders
{
    /**
     * The shopper's matching orders of one group, or of every group without one, newest first, with
     * their store and lines.
     *
     * @return Builder<Order>
     */
    public function orders(User $shopper, ?string $search, ?OrderGroup $group): Builder
    {
        return $this->matching($shopper, $search)
            ->when($group, fn (Builder $query, OrderGroup $wanted) => $query->whereRaw($this->condition($wanted)))
            ->with(['store', ...Order::itemRelations()])
            ->sorted();
    }

    /**
     * How many matching orders each group has, and `all` of them.
     *
     * @return array<string, int>
     */
    public function counts(User $shopper, ?string $search): array
    {
        $query = $this->matching($shopper, $search)->toBase();

        foreach (OrderGroup::cases() as $group) {
            $query->selectRaw("COUNT(*) FILTER (WHERE {$this->condition($group)}) AS {$group->value}");
        }

        $counts = array_map(intval(...), (array) $query->first());

        return ['all' => array_sum($counts), ...$counts];
    }

    /**
     * How many orders the shopper has, and from how many stores, whatever is searched for.
     *
     * @return array{orders_count: int, stores_count: int}
     */
    public function totals(User $shopper): array
    {
        $totals = $shopper->orders()
            ->toBase()
            ->selectRaw('COUNT(*) AS orders_count, COUNT(DISTINCT store_id) AS stores_count')
            ->first();

        return ['orders_count' => (int) $totals->orders_count, 'stores_count' => (int) $totals->stores_count];
    }

    /**
     * The shopper's orders whose number, store name or a product name contains the search, or all of
     * them without one.
     *
     * @return Builder<Order>
     */
    private function matching(User $shopper, ?string $search): Builder
    {
        $orders = Order::query()->whereBelongsTo($shopper);

        if ($search === null) {
            return $orders;
        }

        $pattern = Order::searchPattern($search);

        return $orders->where(fn (Builder $match) => $match
            ->where('number', 'ilike', $pattern)
            ->orWhereHas('store', fn (Builder $store) => $store->where('name', 'ilike', $pattern))
            ->orWhereHas('items', fn (Builder $items) => $items->where('product_name', 'ilike', $pattern)));
    }

    private function condition(OrderGroup $group): string
    {
        return match ($group) {
            OrderGroup::Waiting => "status = 'pending_payment'",
            OrderGroup::OnTheWay => "status = 'confirmed' AND fulfillment_status <> 'delivered'",
            OrderGroup::Delivered => "status = 'confirmed' AND fulfillment_status = 'delivered'",
            OrderGroup::Closed => "status IN ('expired', 'cancelled')",
        };
    }
}
