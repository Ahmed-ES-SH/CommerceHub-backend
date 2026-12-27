<?php

namespace App\Domain\Ledger\Queries;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Enums\LedgerSort;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;

/**
 * The seller's ledger history, and how many entries of each type the whole of it has
 * (contracts/vendor.md §History). Every query starts from the store.
 */
class ListVendorLedger
{
    /**
     * The store's matching entries in the order to list them, with what a row reads: `on_hold` by
     * the application's clock and, for a refund's `taken_from`, when the order's credit is released.
     *
     * @return Builder<VendorLedgerEntry>
     */
    public function entries(Store $store, ?LedgerEntryType $type, ?LedgerSort $sort): Builder
    {
        return VendorLedgerEntry::query()
            ->whereBelongsTo($store)
            ->when($type !== null, fn (Builder $entries) => $entries->where('type', $type))
            ->select('vendor_ledger_entries.*')
            ->selectRaw('vendor_ledger_entries.available_at > ? AS on_hold', [now()])
            ->addSelect(['credit_available_at' => $this->creditAvailableAt()])
            ->withCasts(['on_hold' => 'boolean', 'credit_available_at' => 'datetime'])
            ->with(['order:id,number,grand_total_cents,platform_fee_cents', 'payout:id,reference,note'])
            ->sorted($sort);
    }

    /**
     * How many entries the store has of each type, 0 for one without any.
     *
     * @return array<string, int>
     */
    public function counts(Store $store): array
    {
        $perType = $store->ledgerEntries()
            ->toBase()
            ->selectRaw('type, COUNT(*) AS entries_count')
            ->groupBy('type')
            ->pluck('entries_count', 'type');

        return collect(LedgerEntryType::cases())
            ->mapWithKeys(fn (LedgerEntryType $type) => [$type->value => (int) $perType->get($type->value, 0)])
            ->all();
    }

    /**
     * When the sale credit of the listed entry's order is released, as a subquery of the list.
     *
     * @return Builder<VendorLedgerEntry>
     */
    private function creditAvailableAt(): Builder
    {
        return VendorLedgerEntry::query()
            ->from('vendor_ledger_entries as credits')
            ->select('credits.available_at')
            ->whereColumn('credits.order_id', 'vendor_ledger_entries.order_id')
            ->where('credits.type', LedgerEntryType::SaleCredit);
    }
}
