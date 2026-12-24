<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

/**
 * One store's money as the platform admin sees it (contracts/admin.md `AdminStoreBalance`). Load the
 * stores with ListStoreBalances.
 *
 * @mixin Store
 *
 * @property-read int $available_cents
 * @property-read int $pending_cents
 * @property-read int $paid_out_cents
 * @property-read ?Carbon $last_payout_at
 */
class AdminStoreBalanceResource extends JsonResource
{
    /**
     * @return array{store: array{id: int, slug: string, name: string, theme: object, logo: array{urls: object}|null, initials: string, status: string}, owner_name: string, available_cents: int, pending_cents: int, paid_out_cents: int, last_payout_at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'store' => [
                ...AdminOrderStoreResource::make($this->resource)->resolve($request),
                'status' => $this->status->value,
            ],
            'owner_name' => PersonalDataMask::name($request->user(), $this->owner),
            'available_cents' => $this->available_cents,
            'pending_cents' => $this->pending_cents,
            'paid_out_cents' => $this->paid_out_cents,
            'last_payout_at' => $this->last_payout_at?->toIso8601String(),
        ];
    }
}
