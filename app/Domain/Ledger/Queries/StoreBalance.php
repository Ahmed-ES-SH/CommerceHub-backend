<?php

namespace App\Domain\Ledger\Queries;

use App\Domain\Ledger\Data\BalanceSummary;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;

/**
 * Computes a store's balance from its append-only ledger (data-model.md §VendorLedgerEntry).
 */
class StoreBalance
{
    /**
     * Available is the sum of the entries released by now, pending the sum of the rest; both
     * are computed, never stored. The clock is the application's, never the database's, so
     * the balance follows the time a test freezes.
     */
    public function handle(Store $store): BalanceSummary
    {
        $now = now();

        $totals = VendorLedgerEntry::query()
            ->where('store_id', $store->id)
            ->selectRaw(
                'COALESCE((SUM(amount_cents) FILTER (WHERE available_at <= ?))::bigint, 0) AS available_cents,
                 COALESCE((SUM(amount_cents) FILTER (WHERE available_at > ?))::bigint, 0) AS pending_cents,
                 MIN(available_at) FILTER (WHERE available_at > ?) AS next_available_at',
                [$now, $now, $now],
            )
            ->toBase()
            ->first();

        return new BalanceSummary(
            availableCents: (int) $totals->available_cents,
            pendingCents: (int) $totals->pending_cents,
            nextAvailableAt: $totals->next_available_at === null ? null : Carbon::parse($totals->next_available_at),
        );
    }
}
