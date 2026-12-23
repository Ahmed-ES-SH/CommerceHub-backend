<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Exceptions\ResubmitLimitReached;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Resubmits a rejected store while enforcing its history based rate limit.
 */
class ResubmitStore
{
    public function __construct(private readonly ChangeStoreStatus $changeStoreStatus) {}

    /**
     * @throws ApiException ILLEGAL_TRANSITION or RESUBMIT_LIMIT_REACHED
     */
    public function handle(Store $store, User $vendor): Store
    {
        return DB::transaction(function () use ($store, $vendor): Store {
            $locked = Store::query()->lockForUpdate()->findOrFail($store->id);

            $availableAt = $locked->resubmitAvailableAt();

            if ($availableAt !== null) {
                throw new ResubmitLimitReached($availableAt);
            }

            return $this->changeStoreStatus->handle($locked, StoreStatus::Pending, StoreActorType::Vendor, $vendor);
        });
    }
}
