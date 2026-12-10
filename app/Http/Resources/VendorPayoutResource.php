<?php

namespace App\Http\Resources;

use App\Domain\Ledger\Models\VendorPayout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vendor view of one payout (contracts/vendor.md §Balance and payouts).
 *
 * @mixin VendorPayout
 */
class VendorPayoutResource extends JsonResource
{
    /**
     * @return array{id: int, amount_cents: int, reference: ?string, note: ?string, paid_at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'amount_cents' => $this->amount_cents,
            'reference' => $this->reference,
            'note' => $this->note,
            'paid_at' => $this->paid_at?->toIso8601String(),
        ];
    }
}
