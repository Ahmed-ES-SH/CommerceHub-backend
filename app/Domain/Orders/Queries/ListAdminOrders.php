<?php

namespace App\Domain\Orders\Queries;

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderSort;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * The platform admin's order list, and what it says about all orders whatever is listed
 * (contracts/admin.md §Order list).
 */
class ListAdminOrders
{
    /**
     * The matching orders of every store, in the order to list them, with their store, customer and
     * lines. A search matches the number, the customer's name or the store's name.
     *
     * @param  array<string, string>  $filters  `store`, a store's web address, and the wanted value of any status column
     * @return Builder<Order>
     */
    public function orders(User $viewer, ?string $search, array $filters, ?OrderSort $sort): Builder
    {
        $storeSlug = $filters['store'] ?? null;

        return Order::query()
            ->where(Arr::except($filters, 'store'))
            ->when($storeSlug !== null, fn (Builder $orders) => $orders->whereRelation('store', 'slug', $storeSlug))
            // One group, so that none of the alternatives gets past the filters.
            ->when($search !== null, fn (Builder $orders) => $orders->where(fn (Builder $match) => $match
                ->matchingNumberOrCustomer($search, $viewer)
                ->orWhereHas('store', fn (Builder $store) => $store->where('name', 'ilike', Order::searchPattern($search)))))
            ->with(['store', 'user', ...Order::itemRelations()])
            ->sorted($sort);
    }

    public function allCount(): int
    {
        return Order::query()->count();
    }

    /**
     * Every store that was ever approved, whatever its status now, A to Z.
     *
     * @return Collection<int, object{slug: string, name: string}>
     */
    public function filterStores(): Collection
    {
        return Store::query()
            ->whereHas('statusChanges', fn (Builder $changes) => $changes->where('to_status', StoreStatus::Active))
            ->orderBy('name')
            ->orderBy('id')
            ->toBase()
            ->get(['slug', 'name']);
    }

    public function openRefundFailureCount(): int
    {
        return $this->openRefundFailures()->count();
    }

    /**
     * The longest waiting of the open `refund_failed` alerts, with what the list shows of its order.
     */
    public function oldestOpenRefundFailure(): ?AdminAlert
    {
        return $this->openRefundFailures()
            ->with(['order' => fn (BelongsTo $order) => $order->with(['store', 'user', 'statusChanges.paymentEvent', ...Order::itemRelations()])])
            ->oldest()
            ->orderBy('id')
            ->first();
    }

    /**
     * @return Builder<AdminAlert>
     */
    private function openRefundFailures(): Builder
    {
        return AdminAlert::query()
            ->where('type', AdminAlertType::RefundFailed)
            ->whereNull('resolved_at');
    }
}
