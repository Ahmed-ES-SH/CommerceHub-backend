<?php

namespace App\Http\Resources;

use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Publicly safe status history entry.
 *
 * @mixin StoreStatusChange
 */
class StoreStatusChangeResource extends JsonResource
{
    /**
     * @return array{from: ?string, to: string, actor_type: string, reason: ?string, at: ?string}
     */
    public function toArray(Request $request): array
    {
        return [
            'from' => $this->from_status?->value,
            'to' => $this->to_status->value,
            'actor_type' => $this->actor_type->value,
            'reason' => $this->reason,
            'at' => $this->created_at?->toIso8601String(),
        ];
    }
}
