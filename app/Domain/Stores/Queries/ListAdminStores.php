<?php

namespace App\Domain\Stores\Queries;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\AdminStoreSort;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;

/**
 * The platform admin's store list and its counts (contracts/admin.md §Store list). Both use the same
 * search, so a count never reveals an owner the viewer may not see.
 */
class ListAdminStores
{
    /**
     * The matching stores of one status, or of every status without one, in the order to list them.
     *
     * @return Builder<Store>
     */
    public function stores(User $viewer, ?string $search, ?StoreStatus $status, ?AdminStoreSort $sort): Builder
    {
        $stores = $this->matching($viewer, $search)
            ->withAdminSummary()
            ->when($status, fn (Builder $query, StoreStatus $wanted) => $query->where('status', $wanted));

        $this->order($stores, $status, $sort);

        return $stores;
    }

    /**
     * How many matching stores have each status, and `all` of them.
     *
     * @return array<string, int>
     */
    public function counts(User $viewer, ?string $search): array
    {
        $totals = $this->matching($viewer, $search)
            ->toBase()
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $counts = [];

        foreach (StoreStatus::cases() as $status) {
            $counts[$status->value] = (int) $totals->get($status->value, 0);
        }

        return ['all' => array_sum($counts), ...$counts];
    }

    /**
     * Stores whose name, web address or owner name contains the search, or every store without one.
     * `%`, `_` and `\` are matched as written.
     *
     * @return Builder<Store>
     */
    private function matching(User $viewer, ?string $search): Builder
    {
        $stores = Store::query();

        if ($search === null) {
            return $stores;
        }

        $pattern = '%'.addcslashes($search, '\%_').'%';
        $hidesRealPeople = PersonalDataMask::hidesRealPeople($viewer);

        return $stores->where(fn (Builder $match) => $match
            ->where('name', 'ilike', $pattern)
            ->orWhere('slug', 'ilike', $pattern)
            ->orWhereHas('owner', fn (Builder $owner) => $owner
                ->where('name', 'ilike', $pattern)
                ->when($hidesRealPeople, fn (Builder $visible) => $visible->where('is_demo', true))));
    }

    /**
     * Without a sort the review queue is oldest sent first and every other list A to Z. The id breaks
     * ties, so a store never shows on two pages.
     *
     * @param  Builder<Store>  $stores
     */
    private function order(Builder $stores, ?StoreStatus $status, ?AdminStoreSort $sort): void
    {
        match ($sort) {
            AdminStoreSort::Name => $stores->orderBy('name'),
            AdminStoreSort::NameDesc => $stores->orderByDesc('name'),
            AdminStoreSort::Change => $this->orderByLastChange($stores, 'asc'),
            AdminStoreSort::ChangeDesc => $this->orderByLastChange($stores, 'desc'),
            null => $stores->orderBy($status === StoreStatus::Pending ? 'submitted_at' : 'name'),
        };

        $stores->orderBy('id');
    }

    /**
     * @param  Builder<Store>  $stores
     * @param  'asc'|'desc'  $direction
     */
    private function orderByLastChange(Builder $stores, string $direction): void
    {
        $stores->withMax('statusChanges as last_changed_at', 'created_at')
            ->orderByRaw("last_changed_at {$direction} NULLS LAST");
    }
}
