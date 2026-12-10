<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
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

            if ($locked->status === StoreStatus::Rejected && $this->hasReachedResubmitLimit($locked)) {
                throw new ApiException(ErrorCode::ResubmitLimitReached, 'The store resubmission limit has been reached.');
            }

            return $this->changeStoreStatus->handle($locked, StoreStatus::Pending, StoreActorType::Vendor, $vendor);
        });
    }

    private function hasReachedResubmitLimit(Store $store): bool
    {
        $limit = config('commerce.store_resubmit_limit');
        $windowStart = now()->subHours($limit['window_hours']);

        return $store->statusChanges()
            ->where('from_status', StoreStatus::Rejected)
            ->where('to_status', StoreStatus::Pending)
            ->where('created_at', '>=', $windowStart)
            ->count() >= $limit['attempts'];
    }
}
