<?php

namespace App\Domain\Ledger\Actions;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Models\Order;

/**
 * Credits the store with its share of a paid order: the total minus the platform fee, available
 * after the hold period (FR-010, FR-034). Runs in the transaction that confirms the order. A
 * second call adds nothing: `vendor_ledger_entries_order_once` allows one credit per order.
 */
class RecordSaleCredit
{
    public function handle(Order $order): void
    {
        VendorLedgerEntry::query()->insertOrIgnore([
            'store_id' => $order->store_id,
            'type' => LedgerEntryType::SaleCredit->value,
            'amount_cents' => $order->grand_total_cents - $order->platform_fee_cents,
            'order_id' => $order->id,
            'available_at' => $order->paid_at->copy()->addDays(config('commerce.vendor_funds_hold_days')),
        ]);
    }
}
