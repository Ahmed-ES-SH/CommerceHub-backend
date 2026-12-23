<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A store in the platform admin's list (contracts/admin.md `AdminStore`). Load the store with
 * `withAdminSummary()`.
 *
 * @mixin Store
 */
class AdminStoreResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, description: ?string, logo: array{urls: object}|null, initials: string, theme: object, status: string, submitted_at: string, owner_name: string, sent_again: bool, last_change: array{from: ?string, to: string, at: string}|null}
     */
    public function toArray(Request $request): array
    {
        $lastChange = $this->latestStatusChange;

        return [
            ...StoreCardResource::make($this->resource)->resolve($request),
            'status' => $this->status->value,
            'submitted_at' => $this->submitted_at->toIso8601String(),
            'owner_name' => PersonalDataMask::name($request->user(), $this->owner),
            'sent_again' => $this->sent_again,
            'last_change' => $lastChange === null ? null : AdminStoreHistoryResource::transition($lastChange),
        ];
    }
}
