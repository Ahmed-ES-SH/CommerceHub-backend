<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Ledger\Models\VendorPayout;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payout as the platform admin sees it (contracts/admin.md `AdminPayout`). Load `store` and
 * `paidBy`.
 *
 * @mixin VendorPayout
 */
class AdminPayoutResource extends JsonResource
{
    /**
     * @return array{id: int, amount_cents: int, reference: ?string, note: ?string, is_hidden: bool, paid_at: string, store: AdminOrderStoreResource, paid_by: ?string}
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();
        // Free text that may hold a bank reference or a name, so it is hidden like an alert's note.
        $isHidden = PersonalDataMask::hidesRealPeople($viewer);

        return [
            'id' => $this->id,
            'amount_cents' => $this->amount_cents,
            'reference' => $isHidden ? null : $this->reference,
            'note' => $isHidden ? null : $this->note,
            'is_hidden' => $isHidden,
            'paid_at' => $this->paid_at->toIso8601String(),
            'store' => new AdminOrderStoreResource($this->store),
            'paid_by' => $this->paidBy === null ? null : PersonalDataMask::name($viewer, $this->paidBy),
        ];
    }
}
