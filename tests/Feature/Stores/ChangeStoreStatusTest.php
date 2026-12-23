<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

/*
 * Store state machine (FR-006, data-model.md §Store status machine): legal changes only, one
 * history row per change in the same transaction, and the review columns schema v5 requires.
 */

function storeAtStatus(StoreStatus $status): Store
{
    return match ($status) {
        StoreStatus::Pending => Store::factory()->pending()->create(),
        StoreStatus::Active => Store::factory()->active()->create(),
        StoreStatus::Rejected => Store::factory()->rejected()->create(),
        StoreStatus::Suspended => Store::factory()->suspended()->create(),
    };
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('FR-006 ChangeStoreStatus', function () {
    it('updates the store and writes one history row for each legal transition', function (
        StoreStatus $from,
        StoreStatus $to,
        StoreActorType $actorType,
        ?string $reason,
    ) {
        $store = storeAtStatus($from);
        $actor = User::factory()->create();

        app(ChangeStoreStatus::class)->handle($store, $to, $actorType, $actor, $reason);

        expect($store->status)->toBe($to)
            ->and($store->fresh()->status)->toBe($to)
            ->and(StoreStatusChange::query()->sole())
            ->from_status->toBe($from)
            ->to_status->toBe($to)
            ->actor_type->toBe($actorType)
            ->actor_id->toBe($actor->id)
            ->reason->toBe($reason);
    })->with([
        'pending -> active' => [StoreStatus::Pending, StoreStatus::Active, StoreActorType::Admin, null],
        'pending -> rejected' => [StoreStatus::Pending, StoreStatus::Rejected, StoreActorType::Admin, 'Incomplete details'],
        'rejected -> pending' => [StoreStatus::Rejected, StoreStatus::Pending, StoreActorType::Vendor, null],
        'active -> suspended' => [StoreStatus::Active, StoreStatus::Suspended, StoreActorType::Admin, 'Policy review'],
        'suspended -> active' => [StoreStatus::Suspended, StoreStatus::Active, StoreActorType::Admin, null],
    ]);

    it('writes the required review and submission columns', function (
        StoreStatus $from,
        StoreStatus $to,
        ?string $expectedRejectionReason,
        bool $reviewed,
        bool $resubmitted,
    ) {
        $store = storeAtStatus($from);
        $submittedAt = $store->submitted_at;
        $actor = User::factory()->create();
        $this->travel(1)->hours();

        app(ChangeStoreStatus::class)->handle($store, $to, StoreActorType::Admin, $actor, '  decision  ');

        expect($store->fresh())
            ->rejection_reason->toBe($expectedRejectionReason)
            ->reviewed_at->toEqual($reviewed ? now() : null)
            ->reviewed_by->toBe($reviewed ? $actor->id : null)
            ->submitted_at->toEqual($resubmitted ? now() : $submittedAt);
    })->with([
        'approval stamps review' => [StoreStatus::Pending, StoreStatus::Active, null, true, false],
        'rejection stamps review and reason' => [StoreStatus::Pending, StoreStatus::Rejected, 'decision', true, false],
        'suspension stamps review' => [StoreStatus::Active, StoreStatus::Suspended, null, true, false],
        'reactivation stamps review' => [StoreStatus::Suspended, StoreStatus::Active, null, true, false],
        'resubmission clears review and keeps rejection reason' => [StoreStatus::Rejected, StoreStatus::Pending, 'The store description is incomplete.', false, true],
    ]);

    it('refuses a rejection or a suspension without a non-blank reason and writes nothing (US6 AC2)', function (
        StoreStatus $from,
        StoreStatus $to,
        ?string $reason,
    ) {
        $store = storeAtStatus($from);
        $originalAttributes = $store->fresh()->getAttributes();

        expect(fn () => app(ChangeStoreStatus::class)->handle($store, $to, StoreActorType::System, reason: $reason))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::ValidationFailed));

        expect($store->fresh()->getAttributes())->toBe($originalAttributes)
            ->and(StoreStatusChange::query()->count())->toBe(0);
    })->with([
        'rejection' => [StoreStatus::Pending, StoreStatus::Rejected],
        'suspension' => [StoreStatus::Active, StoreStatus::Suspended],
    ])->with(['no reason' => [null], 'a blank reason' => ['   ']]);

    it('stores the trimmed rejection reason and writes one history row (US6 AC2)', function () {
        $store = Store::factory()->pending()->create();
        $actor = User::factory()->create();

        app(ChangeStoreStatus::class)->handle($store, StoreStatus::Rejected, StoreActorType::Admin, $actor, '  Incomplete details  ');

        expect($store->fresh())
            ->rejection_reason->toBe('Incomplete details')
            ->reviewed_at->toEqual(now())
            ->and(StoreStatusChange::query()->sole())
            ->reason->toBe('Incomplete details');
    });

    it('refuses a store that changed after the admin read it', function (StoreStatus $to, ?string $reason) {
        $store = Store::factory()->pending()->create();
        $actor = User::factory()->create();
        $originalAttributes = $store->fresh()->getAttributes();
        $readAt = Carbon::parse($store->updated_at->toIso8601String())->subMinute();

        expect(fn () => app(ChangeStoreStatus::class)->handle($store, $to, StoreActorType::Admin, $actor, $reason, $readAt))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::StoreChanged));

        expect($store->fresh()->getAttributes())->toBe($originalAttributes)
            ->and(StoreStatusChange::query()->count())->toBe(0);
    })->with([
        'approval' => [StoreStatus::Active, null],
        'rejection' => [StoreStatus::Rejected, 'Incomplete details'],
    ]);

    it('accepts the moment the admin read in another time zone', function () {
        $store = Store::factory()->pending()->create();
        $actor = User::factory()->create();
        $readAt = Carbon::parse($store->updated_at->toIso8601String())->setTimezone('Asia/Baghdad');

        app(ChangeStoreStatus::class)->handle($store, StoreStatus::Active, StoreActorType::Admin, $actor, expectedUpdatedAt: $readAt);

        expect($store->fresh()->status)->toBe(StoreStatus::Active);
    });

    it('reports an illegal transition before a changed store', function () {
        $store = Store::factory()->active()->create();
        $readAt = Carbon::parse($store->updated_at->toIso8601String())->subMinute();

        expect(fn () => app(ChangeStoreStatus::class)->handle($store, StoreStatus::Active, StoreActorType::Admin, expectedUpdatedAt: $readAt))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));
    });

    it('reports a changed store before a missing rejection reason', function () {
        $store = Store::factory()->pending()->create();
        $readAt = Carbon::parse($store->updated_at->toIso8601String())->subMinute();

        expect(fn () => app(ChangeStoreStatus::class)->handle($store, StoreStatus::Rejected, StoreActorType::Admin, expectedUpdatedAt: $readAt))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::StoreChanged));
    });

    it('refuses rejected -> active and same-status requests with ILLEGAL_TRANSITION (US6 AC3)', function (StoreStatus $from, StoreStatus $to) {
        $store = storeAtStatus($from);
        $originalAttributes = $store->fresh()->getAttributes();

        expect(fn () => app(ChangeStoreStatus::class)->handle($store, $to, StoreActorType::Admin))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));

        expect($store->fresh()->getAttributes())->toBe($originalAttributes)
            ->and(StoreStatusChange::query()->count())->toBe(0);
    })->with([
        'rejected -> active' => [StoreStatus::Rejected, StoreStatus::Active],
        'active -> active' => [StoreStatus::Active, StoreStatus::Active],
    ]);

    it('rolls back the store update when the history insert fails', function () {
        $store = Store::factory()->pending()->create();
        StoreStatusChange::creating(fn () => throw new RuntimeException('History insert failed.'));

        expect(fn () => app(ChangeStoreStatus::class)->handle($store, StoreStatus::Active, StoreActorType::Admin))
            ->toThrow(RuntimeException::class, 'History insert failed.');

        expect($store->fresh()->status)->toBe(StoreStatus::Pending)
            ->and(StoreStatusChange::query()->count())->toBe(0);
    });

    it('records null -> pending creation once and refuses a duplicate', function () {
        $store = Store::factory()->pending()->create();
        $originalAttributes = $store->fresh()->getAttributes();
        $actor = User::factory()->create();

        app(ChangeStoreStatus::class)->recordCreation($store, StoreActorType::Vendor, $actor);

        expect(StoreStatusChange::query()->sole())
            ->from_status->toBeNull()
            ->to_status->toBe(StoreStatus::Pending)
            ->actor_type->toBe(StoreActorType::Vendor)
            ->actor_id->toBe($actor->id);

        expect($store->fresh()->getAttributes())->toBe($originalAttributes);

        expect(fn () => app(ChangeStoreStatus::class)->recordCreation($store, StoreActorType::Vendor, $actor))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));
    });

    it('refuses creation history for a store that is not pending', function () {
        $store = Store::factory()->active()->create();

        expect(fn () => app(ChangeStoreStatus::class)->recordCreation($store, StoreActorType::System))
            ->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));

        expect(StoreStatusChange::query()->count())->toBe(0);
    });

    it('does not record an actor id for system status changes', function () {
        $store = Store::factory()->pending()->create();

        app(ChangeStoreStatus::class)->handle($store, StoreStatus::Active, StoreActorType::System, User::factory()->create());

        expect(StoreStatusChange::query()->sole())
            ->actor_type->toBe(StoreActorType::System)
            ->actor_id->toBeNull();
    });

    it('dispatches both revalidation jobs when the store enters or leaves active', function (StoreStatus $from, StoreStatus $to) {
        Queue::fake([RevalidateStorefront::class]);
        $store = storeAtStatus($from);

        app(ChangeStoreStatus::class)->handle($store, $to, StoreActorType::Admin, reason: 'Policy review');

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job) => $job->target === "store:{$store->id}"
            && $job->tags === ["store:{$store->id}"]);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job) => $job->target === 'platform-home'
            && $job->tags === ['featured', 'store-directory']);
    })->with([
        'pending -> active' => [StoreStatus::Pending, StoreStatus::Active],
        'active -> suspended' => [StoreStatus::Active, StoreStatus::Suspended],
        'suspended -> active' => [StoreStatus::Suspended, StoreStatus::Active],
    ]);

    it('does not dispatch revalidation for rejection or resubmission', function (StoreStatus $from, StoreStatus $to, ?string $reason) {
        Queue::fake([RevalidateStorefront::class]);
        $store = storeAtStatus($from);

        app(ChangeStoreStatus::class)->handle($store, $to, StoreActorType::Admin, reason: $reason);

        Queue::assertNothingPushed();
    })->with([
        'pending -> rejected' => [StoreStatus::Pending, StoreStatus::Rejected, 'Incomplete details'],
        'rejected -> pending' => [StoreStatus::Rejected, StoreStatus::Pending, null],
    ]);
});
