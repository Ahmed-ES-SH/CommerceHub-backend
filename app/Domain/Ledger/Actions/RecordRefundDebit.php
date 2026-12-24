<?php

namespace App\Domain\Ledger\Actions;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Models\Order;

/**
 * Takes back the share a cancelled order credited to its store (FR-034): exactly the credit, negated.
 * It is dated like the credit while that is still held, so the two leave the balance together, and
 * never in the past. It stays if the refund later fails, and it may take the balance below zero. An
 * order without a credit gets none, and a second call adds nothing (`vendor_ledger_entries_order_once`).
 */
class RecordRefundDebit
{
    public function handle(Order $order): void
    {
        $credit = VendorLedgerEntry::query()
            ->where('order_id', $order->id)
            ->where('type', LedgerEntryType::SaleCredit)
            ->first();

        if ($credit === null) {
            return;
        }

        VendorLedgerEntry::query()->insertOrIgnore([
            'store_id' => $credit->store_id,
            'type' => LedgerEntryType::RefundDebit->value,
            'amount_cents' => -$credit->amount_cents,
            'order_id' => $order->id,
            'available_at' => $credit->available_at->max(now()),
        ]);
    }
}
