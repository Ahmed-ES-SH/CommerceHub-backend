<?php

namespace App\Http\Resources;

use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vendor view of an owned store (contracts/vendor.md `VendorStore`).
 *
 * @mixin Store
 */
class VendorStoreResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, description: ?string, status: string, rejection_reason: ?string, submitted_at: ?string, reviewed_at: ?string, logo: array{key: string, urls: object}|null, initials: string, theme: object, can_sell: bool, is_writable: bool, status_reason: ?string, has_history: bool, product_count: int, resubmit_available_at: ?string}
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
            'logo' => $this->logo_object_key === null ? null : [
                'key' => $this->logo_object_key,
                // An object, because the resource filter re-indexes numeric-keyed arrays into a list.
                'urls' => (object) $this->logoUrls(),
            ],
            'initials' => $this->initials(),
            /** @var object `{}`, not `[]`, when the store has no theme. */
            'theme' => (object) $this->theme,
            'can_sell' => $this->canSell(),
            'is_writable' => $this->isWritable(),
            'status_reason' => $this->statusReason(),
            'has_history' => $this->hasHistory(),
            'product_count' => $this->products()->count(),
            'resubmit_available_at' => $this->resubmitAvailableAt()?->toIso8601String(),
        ];
    }
}
