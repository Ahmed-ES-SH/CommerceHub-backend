<?php

namespace App\Http\Resources;

use App\Domain\Ledger\Data\BalanceSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vendor view of a store's computed balance (contracts/vendor.md §Balance and payouts).
 *
 * @mixin BalanceSummary
 */
class VendorBalanceResource extends JsonResource
{
    /**
     * @return array{available_cents: int, pending_cents: int, next_available_at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'available_cents' => $this->resource->availableCents,
            'pending_cents' => $this->resource->pendingCents,
            'next_available_at' => $this->resource->nextAvailableAt?->toIso8601String(),
        ];
    }
}
