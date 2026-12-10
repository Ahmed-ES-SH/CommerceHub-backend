<?php

namespace App\Http\Resources;

use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vendor view of one ledger entry (contracts/vendor.md §Balance and payouts).
 *
 * @mixin VendorLedgerEntry
 */
class VendorLedgerEntryResource extends JsonResource
{
    /**
     * @return array{id: int, type: string, amount_cents: int, order: array{number: string}|null, payout_id: ?int, available_at: ?string, created_at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'amount_cents' => $this->amount_cents,
            'order' => $this->whenLoaded('order', fn (Order $order): array => ['number' => $order->number]),
            'payout_id' => $this->payout_id,
            'available_at' => $this->available_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
