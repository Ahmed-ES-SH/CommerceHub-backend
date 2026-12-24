<?php

namespace App\Http\Resources;

use App\Domain\Ledger\Data\VendorBalance;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vendor view of a store's computed balance (contracts/vendor.md §Balance).
 *
 * @mixin VendorBalance
 */
class VendorBalanceResource extends JsonResource
{
    /**
     * @return array{available_cents: int, pending_cents: int, next_available_at: ?string, totals: array{customers_paid_cents: int, orders_count: int, platform_fee_cents: int, paid_out_cents: int, payouts_count: int, balance_cents: int}, release_days: list<array{date: string, amount_cents: int}>, later_cents: int, owed_refunds: list<array{id: int, order_number: string, amount_cents: int, created_at: string}>}
     */
    public function toArray(Request $request): array
    {
        return [
            'available_cents' => $this->resource->summary->availableCents,
            'pending_cents' => $this->resource->summary->pendingCents,
            'next_available_at' => $this->resource->summary->nextAvailableAt?->toIso8601String(),
            'totals' => [
                'customers_paid_cents' => $this->resource->customersPaidCents,
                'orders_count' => $this->resource->ordersCount,
                'platform_fee_cents' => $this->resource->platformFeeCents,
                'paid_out_cents' => $this->resource->paidOutCents,
                'payouts_count' => $this->resource->payoutsCount,
                'balance_cents' => $this->resource->balanceCents(),
            ],
            'release_days' => $this->resource->releaseDays,
            'later_cents' => $this->resource->laterCents(),
            'owed_refunds' => $this->resource->owedRefunds->map(fn (VendorLedgerEntry $refund): array => [
                'id' => $refund->id,
                'order_number' => $refund->order_number,
                'amount_cents' => $refund->amount_cents,
                'created_at' => $refund->created_at->toIso8601String(),
            ])->all(),
        ];
    }
}
