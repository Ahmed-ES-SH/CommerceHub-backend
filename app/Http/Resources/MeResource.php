<?php

namespace App\Http\Resources;

use App\Domain\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The signed-in user with derived roles (contracts/customer.md `Me`). Expects `store` loaded.
 *
 * @mixin User
 */
class MeResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, email: string, email_verified_at: ?string, locale: string, is_platform_admin: bool, is_demo: bool, demo_role: ?string, store: array{id: int, slug: string, name: string, status: string, can_sell: bool, rejection_reason: ?string, status_reason: ?string}|null}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'email_verified_at' => $this->email_verified_at?->toIso8601String(),
            'locale' => $this->locale,
            'is_platform_admin' => $this->is_platform_admin,
            'is_demo' => $this->is_demo,
            'demo_role' => $this->demo_role?->value,
            'store' => $this->store === null ? null : [
                'id' => $this->store->id,
                'slug' => $this->store->slug,
                'name' => $this->store->name,
                'status' => $this->store->status->value,
                'can_sell' => $this->store->canSell(),
                'rejection_reason' => $this->store->rejection_reason,
                'status_reason' => $this->store->statusReason(),
            ],
        ];
    }
}
