<?php

namespace App\Domain\Ledger\Queries;

use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;

/**
 * The platform admin's payout list and the store it is filtered by (contracts/admin.md §Payout list).
 */
class ListAdminPayouts
{
    /**
     * The payouts of one store, or of every store without a web address, newest first, with their
     * store and the admin who recorded them.
     *
     * @return Builder<VendorPayout>
     */
    public function payouts(?string $storeSlug): Builder
    {
        return VendorPayout::query()
            ->when($storeSlug !== null, fn (Builder $payouts) => $payouts->whereRelation('store', 'slug', $storeSlug))
            ->with(['store', 'paidBy'])
            ->latest('paid_at')
            ->latest('id');
    }

    /**
     * The store that has the web address, with or without payouts.
     */
    public function filterStore(?string $storeSlug): ?Store
    {
        return $storeSlug === null ? null : Store::query()->where('slug', $storeSlug)->first();
    }
}
