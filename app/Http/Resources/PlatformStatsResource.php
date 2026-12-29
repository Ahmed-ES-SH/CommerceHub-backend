<?php

namespace App\Http\Resources;

use App\Domain\Reporting\Data\PlatformFigures;
use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The numbers of the admin's Overview (contracts/admin.md `PlatformStats`).
 *
 * @mixin PlatformFigures
 */
class PlatformStatsResource extends JsonResource
{
    /**
     * @return array{sales_volume_cents: int, commission_cents: int, paid_out_cents: int, payout_count: int, store_balance_cents: int, orders_total: int, active_stores: int, top_stores: list<array{store: array{id: int, slug: string, name: string, theme: object, logo: array{urls: object}|null, initials: string}, status: string, sales_volume_cents: int, commission_cents: int}>}
     */
    public function toArray(Request $request): array
    {
        return [
            'sales_volume_cents' => $this->resource->salesVolumeCents,
            'commission_cents' => $this->resource->commissionCents,
            'paid_out_cents' => $this->resource->paidOutCents,
            'payout_count' => $this->resource->payoutCount,
            'store_balance_cents' => $this->resource->storeBalanceCents,
            'orders_total' => $this->resource->ordersTotal,
            'active_stores' => $this->resource->activeStores,
            'top_stores' => $this->resource->topStores->map(fn (Store $store): array => [
                'store' => AdminOrderStoreResource::make($store)->resolve($request),
                'status' => $store->status->value,
                'sales_volume_cents' => $store->sales_volume_cents,
                'commission_cents' => $store->commission_cents,
            ])->all(),
        ];
    }
}
