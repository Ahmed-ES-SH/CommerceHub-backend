<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An account in the platform admin's list (contracts/admin.md `AdminUser`). Load the user with `store`
 * and the count of its orders.
 *
 * @mixin User
 */
class AdminUserResource extends JsonResource
{
    /**
     * @return array{id: int, name: string, email: string, joined_at: string, is_platform_admin: bool, is_demo: bool, orders_count: int, store: AdminOrderStoreResource|null}
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'name' => PersonalDataMask::name($viewer, $this->resource),
            'email' => PersonalDataMask::email($viewer, $this->resource),
            'joined_at' => $this->created_at->toIso8601String(),
            'is_platform_admin' => $this->is_platform_admin,
            'is_demo' => $this->is_demo,
            'orders_count' => (int) $this->orders_count,
            'store' => $this->store === null ? null : new AdminOrderStoreResource($this->store),
        ];
    }
}
