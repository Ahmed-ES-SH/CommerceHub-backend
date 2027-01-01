<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Carbon\CarbonImmutable;

/**
 * Makes the demo store an open store with its sample settings, whatever was done to it: it starts
 * again as a new store that the system approved. A store that exists keeps its id. Runs after
 * ClearDemoStore, which removes the earlier status history.
 */
class RestoreDemoStore
{
    public function __construct(private readonly ChangeStoreStatus $changeStoreStatus) {}

    /**
     * @param  int  $storeId  of the demo store, or the one reserved for it before the first restore
     * @param  array{name: string, slug: string, description: string, theme: array{primary_color: string, font: string}}  $settings
     */
    public function handle(int $storeId, User $vendor, array $settings, CarbonImmutable $openedAt): Store
    {
        $store = Store::query()->find($storeId)
            ?? (new Store)->forceFill(['id' => $storeId, 'owner_id' => $vendor->id, 'slug' => $settings['slug']]);

        $store->forceFill([
            'name' => $settings['name'],
            'description' => $settings['description'],
            'theme' => $settings['theme'],
            'logo_object_key' => null,
            'status' => StoreStatus::Pending,
            'rejection_reason' => null,
            'submitted_at' => $openedAt,
            'reviewed_at' => null,
            'reviewed_by' => null,
            'is_demo' => true,
            'is_sandbox' => false,
            'created_at' => $openedAt,
        ])->save();

        $this->open($store, $vendor, $openedAt);

        return $store;
    }

    private function open(Store $store, User $vendor, CarbonImmutable $openedAt): void
    {
        $approvedAt = $openedAt->addHour();

        $this->changeStoreStatus->recordCreation($store, StoreActorType::Vendor, $vendor);
        $this->changeStoreStatus->handle($store, StoreStatus::Active, StoreActorType::System);

        // The history is written in the present; the sample store opened long ago.
        foreach ([[StoreStatus::Pending, $openedAt], [StoreStatus::Active, $approvedAt]] as [$status, $at]) {
            StoreStatusChange::query()->where('store_id', $store->id)->where('to_status', $status)->update(['created_at' => $at]);
        }

        $store->forceFill(['reviewed_at' => $approvedAt])->save();
    }
}
