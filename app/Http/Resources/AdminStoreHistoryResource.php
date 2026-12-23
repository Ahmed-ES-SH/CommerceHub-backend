<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A history entry with who made it (contracts/admin.md `AdminStoreDetails.history`). Load `actor`.
 *
 * @mixin StoreStatusChange
 */
class AdminStoreHistoryResource extends JsonResource
{
    /**
     * The change itself, which the store list also sends as `last_change`.
     *
     * @return array{from: ?string, to: string, at: string}
     */
    public static function transition(StoreStatusChange $change): array
    {
        return [
            'from' => $change->from_status?->value,
            'to' => $change->to_status->value,
            'at' => $change->created_at->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, from: ?string, to: string, at: string, reason: ?string, actor: array{kind: string, name: ?string}}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            ...self::transition($this->resource),
            'reason' => $this->reason,
            'actor' => [
                'kind' => $this->actor_type->value,
                // No account for a system change, or once the account is deleted.
                'name' => $this->actor === null ? null : PersonalDataMask::name($request->user(), $this->actor),
            ],
        ];
    }
}
