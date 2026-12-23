<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Stores\Data\AdminStoreDetails;
use App\Domain\Stores\Enums\StoreStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One store as the platform admin reviews it (contracts/admin.md `AdminStoreDetails`), also the
 * answer to every decision about it.
 *
 * @property AdminStoreDetails $resource
 */
class AdminStoreDetailsResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, description: ?string, logo: array{urls: object}|null, initials: string, theme: object, status: string, submitted_at: string, owner_name: string, sent_again: bool, last_change: array{from: ?string, to: string, at: string}|null, owner: array{id: int, name: string, email: string, is_hidden: bool}, updated_at: string, rejection_reason: ?string, ever_approved: bool, counts: array{products: int, orders: int, subscribers: int}, history: list<array{id: int, from: ?string, to: string, at: string, reason: ?string, actor: array{kind: string, name: ?string}}>, balance: array{available_cents: int, pending_cents: int, paid_out_cents: int}, window_photos: list<array<string, mixed>>}
     */
    public function toArray(Request $request): array
    {
        $store = $this->resource->store;
        $balance = $this->resource->balance;
        $viewer = $request->user();

        return [
            ...AdminStoreResource::make($store)->resolve($request),
            'owner' => [
                'id' => $store->owner->id,
                'name' => PersonalDataMask::name($viewer, $store->owner),
                'email' => PersonalDataMask::email($viewer, $store->owner),
                'is_hidden' => PersonalDataMask::hides($viewer, $store->owner),
            ],
            'updated_at' => $store->updated_at->toIso8601String(),
            'rejection_reason' => $store->rejection_reason,
            'ever_approved' => $store->statusChanges->contains('to_status', StoreStatus::Active),
            'counts' => [
                'products' => (int) $store->all_products_count,
                'orders' => (int) $store->all_orders_count,
                'subscribers' => (int) $store->active_subscribers_count,
            ],
            'history' => AdminStoreHistoryResource::collection($store->statusChanges)->resolve($request),
            'balance' => [
                'available_cents' => $balance->availableCents,
                'pending_cents' => $balance->pendingCents,
                'paid_out_cents' => (int) $store->paid_out_cents,
            ],
            'window_photos' => ProductImageResource::collection($this->resource->windowPhotos)->resolve($request),
        ];
    }
}
