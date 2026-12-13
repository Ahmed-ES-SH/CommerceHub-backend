<?php

namespace App\Http\Resources;

use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Store review view for platform admins.
 *
 * @mixin Store
 */
class AdminStoreResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, description: ?string, status: string, rejection_reason: ?string, submitted_at: ?string, reviewed_at: ?string, updated_at: ?string, reviewed_by: ?int, can_sell: bool, is_demo: bool, owner: array{id: int, name: string, email: string}|MissingValue}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'status' => $this->status->value,
            'rejection_reason' => $this->rejection_reason,
            'submitted_at' => $this->submitted_at?->toIso8601String(),
            'reviewed_at' => $this->reviewed_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'reviewed_by' => $this->reviewed_by,
            'can_sell' => $this->canSell(),
            'is_demo' => $this->is_demo,
            'owner' => $this->whenLoaded('owner', fn (): array => [
                'id' => $this->owner->id,
                'name' => $this->owner->name,
                'email' => $this->owner->email,
            ]),
        ];
    }
}
