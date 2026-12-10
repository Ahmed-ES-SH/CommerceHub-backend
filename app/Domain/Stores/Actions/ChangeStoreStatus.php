<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of a store's status (FR-006, constitution IV). Locks the store, checks the state
 * machine, updates the review columns and writes one `store_status_history` row in one
 * transaction; storefront revalidation is queued after commit when the store enters or leaves
 * `active`. New stores get their initial null → pending row from recordCreation().
 */
class ChangeStoreStatus
{
    /**
     * @throws ApiException ILLEGAL_TRANSITION or VALIDATION_FAILED
     */
    public function handle(
        Store $store,
        StoreStatus $to,
        StoreActorType $actorType,
        ?User $actor = null,
        ?string $reason = null,
    ): Store {
        DB::transaction(function () use ($store, $to, $actorType, $actor, $reason): void {
            $locked = Store::query()->lockForUpdate()->findOrFail($store->id);
            $from = $locked->status;

            $normalizedReason = filled($reason) ? trim($reason) : null;

            $this->validateTransition($locked, $to, $normalizedReason);
            $this->updateStoreColumns($locked, $to, $actor, $normalizedReason);
            $locked->save();

            StoreStatusChange::query()->create([
                'store_id' => $locked->id,
                'from_status' => $from,
                'to_status' => $to,
                'actor_type' => $actorType,
                'actor_id' => $this->actorId($actorType, $actor),
                'reason' => $normalizedReason,
            ]);

            $this->revalidateIfNeeded($locked, $from, $to);
        });

        return $store->refresh();
    }

    /**
     * @throws ApiException ILLEGAL_TRANSITION
     */
    public function recordCreation(Store $store, StoreActorType $actorType, ?User $actor = null): Store
    {
        DB::transaction(function () use ($store, $actorType, $actor): void {
            $locked = Store::query()->lockForUpdate()->findOrFail($store->id);

            $this->validateCreation($locked);

            StoreStatusChange::query()->create([
                'store_id' => $locked->id,
                'from_status' => null,
                'to_status' => StoreStatus::Pending,
                'actor_type' => $actorType,
                'actor_id' => $this->actorId($actorType, $actor),
                'reason' => null,
            ]);
        });

        return $store->refresh();
    }

    /**
     * @throws ApiException ILLEGAL_TRANSITION or VALIDATION_FAILED
     */
    private function validateTransition(Store $store, StoreStatus $to, ?string $reason): void
    {
        if (! $store->status->canTransitionTo($to)) {
            throw new ApiException(
                ErrorCode::IllegalTransition,
                "Store {$store->id}: status cannot move from {$store->status->value} to {$to->value}.",
            );
        }

        if ($to === StoreStatus::Rejected && $reason === null) {
            throw new ApiException(ErrorCode::ValidationFailed, 'A rejection needs a reason.');
        }
    }

    private function updateStoreColumns(Store $store, StoreStatus $to, ?User $actor, ?string $reason): void
    {
        $store->status = $to;

        if ($to === StoreStatus::Pending) {
            $store->submitted_at = now();
            $store->reviewed_at = null;
            $store->reviewed_by = null;

            return;
        }

        $store->reviewed_at = now();
        $store->reviewed_by = $actor?->id;

        if ($to === StoreStatus::Rejected) {
            $store->rejection_reason = $reason;
        } elseif ($to === StoreStatus::Active) {
            $store->rejection_reason = null;
        }
    }

    private function actorId(StoreActorType $actorType, ?User $actor): ?int
    {
        return $actorType === StoreActorType::System ? null : $actor?->id;
    }

    /**
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function validateCreation(Store $store): void
    {
        if ($store->status !== StoreStatus::Pending || $store->statusChanges()->exists()) {
            throw new ApiException(ErrorCode::IllegalTransition, "Store {$store->id}: creation is recorded only once, for a pending store.");
        }
    }

    private function revalidateIfNeeded(Store $store, StoreStatus $from, StoreStatus $to): void
    {
        if ($from === StoreStatus::Active || $to === StoreStatus::Active) {
            DB::afterCommit(function () use ($store): void {
                dispatch(RevalidateStorefront::forStore($store));
                dispatch(RevalidateStorefront::forPlatformHome());
            });
        }
    }
}
