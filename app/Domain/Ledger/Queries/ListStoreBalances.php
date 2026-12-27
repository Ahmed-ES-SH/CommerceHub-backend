<?php

namespace App\Domain\Ledger\Queries;

use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What every store is owed and has been paid, for the platform admin
 * (contracts/admin.md §Store balances).
 */
class ListStoreBalances
{
    /**
     * Every store with a ledger entry, the one owed the most first, each with its owner and with
     * `available_cents`, `pending_cents`, `paid_out_cents` and `last_payout_at`. One statement reads
     * all the balances, at one moment of the application's clock (see StoreBalance).
     *
     * @return Collection<int, Store>
     */
    public function stores(): Collection
    {
        return Store::query()
            ->joinSub($this->ledgerTotals(), 'ledger', 'ledger.store_id', '=', 'stores.id')
            ->leftJoinSub($this->payoutTotals(), 'payouts', 'payouts.store_id', '=', 'stores.id')
            ->select(['stores.*', 'ledger.available_cents', 'ledger.pending_cents', 'payouts.last_payout_at'])
            ->selectRaw('COALESCE(payouts.paid_out_cents, 0) AS paid_out_cents')
            ->withCasts([
                'available_cents' => 'integer',
                'pending_cents' => 'integer',
                'paid_out_cents' => 'integer',
                'last_payout_at' => 'datetime',
            ])
            ->with('owner')
            ->orderByDesc('ledger.available_cents')
            ->orderBy('stores.name')
            ->orderBy('stores.id')
            ->get();
    }

    /**
     * The sums of the listed rows. A store's debt is never taken from another store's money, so only
     * balances above zero are ready to pay out.
     *
     * @param  Collection<int, Store>  $stores  as stores() returns them
     * @return array{ready_to_pay_out_cents: int, payable_store_count: int, pending_cents: int, paid_out_cents: int}
     */
    public function totals(Collection $stores): array
    {
        $payable = $stores->where('available_cents', '>', 0);

        return [
            'ready_to_pay_out_cents' => $payable->sum('available_cents'),
            'payable_store_count' => $payable->count(),
            'pending_cents' => $stores->sum('pending_cents'),
            'paid_out_cents' => $stores->sum('paid_out_cents'),
        ];
    }

    /**
     * One row per store, summed before the join so that no payout multiplies an entry.
     *
     * @return Builder<VendorLedgerEntry>
     */
    private function ledgerTotals(): Builder
    {
        $now = now();

        return VendorLedgerEntry::query()
            ->select('store_id')
            ->selectRaw(
                'COALESCE((SUM(amount_cents) FILTER (WHERE available_at <= ?))::bigint, 0) AS available_cents,
                 COALESCE((SUM(amount_cents) FILTER (WHERE available_at > ?))::bigint, 0) AS pending_cents',
                [$now, $now],
            )
            ->groupBy('store_id');
    }

    /**
     * @return Builder<VendorPayout>
     */
    private function payoutTotals(): Builder
    {
        return VendorPayout::query()
            ->selectRaw('store_id, SUM(amount_cents)::bigint AS paid_out_cents, MAX(paid_at) AS last_payout_at')
            ->groupBy('store_id');
    }
}
