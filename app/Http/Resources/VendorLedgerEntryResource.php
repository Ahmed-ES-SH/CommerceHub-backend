<?php

namespace App\Http\Resources;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vendor view of one ledger entry (contracts/vendor.md §History), as ListVendorLedger loads it.
 *
 * @mixin VendorLedgerEntry
 */
class VendorLedgerEntryResource extends JsonResource
{
    /**
     * @return array{id: int, type: string, amount_cents: int, order: array{number: string}|null, payout_id: ?int, available_at: string, created_at: string, order_total_cents: ?int, platform_fee_cents: ?int, reference: ?string, note: ?string, on_hold: bool, taken_from: 'pending'|'available'|null}
     */
    public function toArray(Request $request): array
    {
        $soldOrder = $this->type === LedgerEntryType::SaleCredit ? $this->order : null;

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'amount_cents' => $this->amount_cents,
            'order' => $this->order === null ? null : ['number' => $this->order->number],
            'payout_id' => $this->payout_id,
            'available_at' => $this->available_at->toIso8601String(),
            'created_at' => $this->created_at->toIso8601String(),
            'order_total_cents' => $soldOrder?->grand_total_cents,
            'platform_fee_cents' => $soldOrder?->platform_fee_cents,
            'reference' => $this->payout?->reference,
            'note' => $this->payout?->note,
            'on_hold' => $this->on_hold,
            'taken_from' => $this->takenFrom(),
        ];
    }

    /**
     * A refund dated like the order's credit left the money on hold with it; a later one was taken
     * from the available balance.
     */
    private function takenFrom(): ?string
    {
        if ($this->type !== LedgerEntryType::RefundDebit) {
            return null;
        }

        return $this->available_at->greaterThan($this->credit_available_at) ? 'available' : 'pending';
    }
}
