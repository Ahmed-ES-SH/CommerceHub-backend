<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Jobs\ExpireSuspendedStoreOrder;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Mail\StoreApproved;
use App\Mail\StoreRejected;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The only writer of a store's status (FR-006, constitution IV). Locks the store, checks the state
 * machine, updates the review columns and writes one `store_status_history` row in one
 * transaction. After the commit, storefront revalidation is queued when the store enters or leaves
 * `active`, a suspension queues one job to end each unpaid order, and the owner is emailed an admin's
 * answer to a review. New stores get their initial null → pending row from recordCreation().
 */
class ChangeStoreStatus
{
    /**
     * @param  CarbonInterface|null  $expectedUpdatedAt  the moment the admin read the store; when given
     *                                                   and the locked row moved on, the change is refused
     * @param  StoreStatus|null  $expectedStatus  the only status an action narrower than the state
     *                                            machine may start from
     *
     * @throws ApiException ILLEGAL_TRANSITION, STORE_CHANGED or VALIDATION_FAILED
     */
    public function handle(
        Store $store,
        StoreStatus $to,
        StoreActorType $actorType,
        ?User $actor = null,
        ?string $reason = null,
        ?CarbonInterface $expectedUpdatedAt = null,
        ?StoreStatus $expectedStatus = null,
    ): Store {
        DB::transaction(function () use ($store, $to, $actorType, $actor, $reason, $expectedUpdatedAt, $expectedStatus): void {
            $locked = Store::query()->lockForUpdate()->findOrFail($store->id);
            $from = $locked->status;

            $normalizedReason = filled($reason) ? trim($reason) : null;

            $this->validateTransition($locked, $to, $expectedStatus);
            $this->validateStoreUnchanged($locked, $expectedUpdatedAt);
            $this->validateReason($to, $normalizedReason);
            $this->updateStoreColumns($locked, $to, $actor, $normalizedReason);
            $locked->save();

            $change = StoreStatusChange::query()->create([
                'store_id' => $locked->id,
                'from_status' => $from,
                'to_status' => $to,
                'actor_type' => $actorType,
                'actor_id' => $this->actorId($actorType, $actor),
                'reason' => $normalizedReason,
            ]);

            $this->revalidateIfNeeded($locked, $from, $to);
            $this->endUnpaidOrdersIfSuspended($locked, $to);
            $this->emailReviewAnswer($locked, $change);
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
     * @throws ApiException ILLEGAL_TRANSITION
     */
    private function validateTransition(Store $store, StoreStatus $to, ?StoreStatus $expectedStatus): void
    {
        $isExpectedStart = $expectedStatus === null || $store->status === $expectedStatus;

        if (! $isExpectedStart || ! $store->status->canTransitionTo($to)) {
            throw new ApiException(
                ErrorCode::IllegalTransition,
                "Store {$store->id}: status cannot move from {$store->status->value} to {$to->value}.",
            );
        }
    }

    /**
     * The store must still be the one the admin read (FR-006). Whole seconds are compared, because
     * the database and the JSON both hold seconds and the time zone of the request is irrelevant.
     *
     * @throws ApiException STORE_CHANGED
     */
    private function validateStoreUnchanged(Store $store, ?CarbonInterface $expectedUpdatedAt): void
    {
        if ($expectedUpdatedAt === null) {
            return;
        }

        $updatedAt = $store->updated_at;

        if ($updatedAt !== null && $updatedAt->timestamp === $expectedUpdatedAt->timestamp) {
            return;
        }

        throw new ApiException(
            ErrorCode::StoreChanged,
            "Store {$store->id}: it changed after it was read.",
        );
    }

    /**
     * @throws ApiException VALIDATION_FAILED
     */
    private function validateReason(StoreStatus $to, ?string $reason): void
    {
        if (in_array($to, [StoreStatus::Rejected, StoreStatus::Suspended], true) && $reason === null) {
            throw new ApiException(ErrorCode::ValidationFailed, 'A rejection or a suspension needs a reason.');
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

    /**
     * After the commit, because the jobs call Stripe and lock orders, and neither may happen while
     * the store is locked: a payment locks the order first and then needs the store.
     */
    private function endUnpaidOrdersIfSuspended(Store $store, StoreStatus $to): void
    {
        if ($to !== StoreStatus::Suspended) {
            return;
        }

        DB::afterCommit(function () use ($store): void {
            $store->orders()
                ->where('status', OrderStatus::PendingPayment)
                ->get()
                ->each(fn (Order $order) => ExpireSuspendedStoreOrder::dispatch($order));
        });
    }

    /**
     * An admin's answer to a store that waited for review (FR-EM-1). A reactivation also makes a store
     * active and sends nothing, and neither does anything the system or a seeder does.
     */
    private function emailReviewAnswer(Store $store, StoreStatusChange $change): void
    {
        if ($change->actor_type !== StoreActorType::Admin || $change->from_status !== StoreStatus::Pending) {
            return;
        }

        $email = $change->to_status === StoreStatus::Active ? new StoreApproved($store) : new StoreRejected($change);

        Mail::to($store->owner)->queue($email);
    }
}
