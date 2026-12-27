<?php

namespace App\Domain\Ledger\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Data\NewPayout;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Ledger\Queries\StoreBalance;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

/**
 * Records money paid to a store outside the platform, with its `payout_debit`, never more than is
 * available (FR-010, US-STORE-07). A payout can't be changed or deleted, so a repeated request is
 * refused by the total paid out that it carries.
 *
 * It locks the store's row first. A ledger entry being written for the store holds a key lock on that
 * row, so a cancel and a payout wait for each other, and everything read after the lock stays true
 * until the commit (under PostgreSQL's READ COMMITTED, each later statement sees what was committed
 * while it waited). It waits for no order or variant, so it can't deadlock with a cancel or a payment.
 */
class RecordVendorPayout
{
    public function __construct(private StoreBalance $storeBalance) {}

    /**
     * @throws ApiException PAYOUTS_CHANGED or INSUFFICIENT_BALANCE, with nothing written
     */
    public function handle(Store $store, NewPayout $payout, User $admin): VendorPayout
    {
        return DB::transaction(function () use ($store, $payout, $admin): VendorPayout {
            Store::query()->lockForUpdate()->findOrFail($store->id);
            $this->ensurePayable($store, $payout);

            return $this->record($store, $payout, $admin);
        });
    }

    /**
     * @throws ApiException PAYOUTS_CHANGED or INSUFFICIENT_BALANCE
     */
    private function ensurePayable(Store $store, NewPayout $payout): void
    {
        $balance = $this->storeBalance->handle($store);
        $details = [
            'available_cents' => $balance->availableCents,
            'pending_cents' => $balance->pendingCents,
            'paid_out_cents' => (int) $store->payouts()->sum('amount_cents'),
        ];

        if ($details['paid_out_cents'] !== $payout->paidOutCentsSeen) {
            throw new ApiException(
                ErrorCode::PayoutsChanged,
                'The total paid out to this store is not the one that was sent.',
                [...$details, 'newest_payout' => $this->newestPayout($store)],
            );
        }

        if ($payout->amountCents > $balance->availableCents) {
            throw new ApiException(ErrorCode::InsufficientBalance, "The amount is more than the store's available balance.", $details);
        }
    }

    /**
     * @return array{amount_cents: int, reference: ?string, paid_at: string}|null
     */
    private function newestPayout(Store $store): ?array
    {
        $newest = $store->payouts()->latest('paid_at')->latest('id')->first();

        return $newest === null ? null : [
            'amount_cents' => $newest->amount_cents,
            'reference' => $newest->reference,
            'paid_at' => $newest->paid_at->toIso8601String(),
        ];
    }

    private function record(Store $store, NewPayout $payout, User $admin): VendorPayout
    {
        $paidAt = now();
        $recorded = $store->payouts()->create([
            'amount_cents' => $payout->amountCents,
            'reference' => $payout->reference,
            'note' => $payout->note,
            'paid_by' => $admin->id,
            'paid_at' => $paidAt,
        ]);
        $recorded->ledgerEntry()->create([
            'store_id' => $store->id,
            'type' => LedgerEntryType::PayoutDebit,
            'amount_cents' => -$payout->amountCents,
            'available_at' => $paidAt,
        ]);

        return $recorded;
    }
}
