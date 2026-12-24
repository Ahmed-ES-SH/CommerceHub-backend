<?php

namespace App\Domain\Orders\Queries;

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderSort;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use BackedEnum;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use stdClass;

/**
 * The seller's order list, what it says about all of the store's orders, and one order's place among
 * them (contracts/vendor.md §Orders). Every query starts from the store, so no other store's order
 * can appear.
 */
class ListVendorOrders
{
    private const array STATUS_FILTERS = ['status', 'payment_status', 'fulfillment_status'];

    /**
     * The store's matching orders in the order to list them, with what a row reads. A filter that is
     * null was not asked for.
     *
     * @param  User  $viewer  decides which customers' names the search may match
     * @param  array{status: ?OrderStatus, payment_status: ?PaymentStatus, fulfillment_status: ?FulfillmentStatus, q: ?string, sort: ?OrderSort}  $filters
     * @return Builder<Order>
     */
    public function orders(Store $store, User $viewer, array $filters): Builder
    {
        $orders = Order::query()
            ->whereBelongsTo($store)
            ->where(array_filter(Arr::only($filters, self::STATUS_FILTERS)))
            ->with($this->rowRelations())
            ->sorted($filters['sort']);

        if ($filters['q'] !== null) {
            $orders->matchingNumberOrCustomer($filters['q'], $viewer);
        }

        return $orders;
    }

    /**
     * All of the store's orders by status and, of the confirmed ones, by delivery step.
     *
     * @return array{counts: array<string, int>, confirmed_by_delivery: array<string, int>}
     */
    public function counts(Store $store): array
    {
        $groups = $store->orders()
            ->toBase()
            ->select(['status', 'fulfillment_status'])
            ->selectRaw('COUNT(*) AS orders_count')
            ->groupBy('status', 'fulfillment_status')
            ->get();
        $byStatus = $this->tally($groups, 'status', OrderStatus::cases());
        $confirmed = $groups->where('status', OrderStatus::Confirmed->value);

        return [
            'counts' => ['all' => array_sum($byStatus), ...$byStatus],
            'confirmed_by_delivery' => $this->tally($confirmed, 'fulfillment_status', FulfillmentStatus::cases()),
        ];
    }

    /**
     * The oldest order that is paid and waits for its preparation to start, or null without one.
     */
    public function nextToPrepare(Store $store): ?Order
    {
        return $store->orders()
            ->where('status', OrderStatus::Confirmed)
            ->where('payment_status', PaymentStatus::Paid)
            ->where('fulfillment_status', FulfillmentStatus::Unfulfilled)
            ->with($this->rowRelations())
            ->sorted(OrderSort::Oldest)
            ->first();
    }

    /**
     * The numbers of the store's orders placed just after and just before this one, as the list sorts
     * them without a sort: by time, then id. Null at either end.
     *
     * @return array{newer_number: ?string, older_number: ?string}
     */
    public function neighbours(Store $store, Order $order): array
    {
        $place = [$order->created_at, $order->id];

        return [
            'newer_number' => $store->orders()->whereRowValues(['created_at', 'id'], '>', $place)->sorted(OrderSort::Oldest)->value('number'),
            'older_number' => $store->orders()->whereRowValues(['created_at', 'id'], '<', $place)->sorted()->value('number'),
        ];
    }

    /**
     * @return array<int|string, Closure|string>
     */
    private function rowRelations(): array
    {
        return ['user', ...Order::itemRelations()];
    }

    /**
     * How many orders there are with each of the values, 0 for one without any.
     *
     * @param  Collection<int, stdClass>  $groups  rows with the column and their `orders_count`
     * @param  list<BackedEnum>  $values
     * @return array<string, int>
     */
    private function tally(Collection $groups, string $column, array $values): array
    {
        return collect($values)
            ->mapWithKeys(fn (BackedEnum $value) => [$value->value => (int) $groups->where($column, $value->value)->sum('orders_count')])
            ->all();
    }
}
