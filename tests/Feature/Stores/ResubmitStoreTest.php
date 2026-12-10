<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Support\Carbon;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('US-STORE-03 FR-011 resubmit store', function () {
    it('shows the rejection reason', function () {
        $store = Store::factory()->rejected()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/store')->assertOk()
            ->assertJsonPath('data.rejection_reason', $store->rejection_reason);
    });

    it('resubmits a rejected store with a fresh timestamp and one vendor history row', function () {
        $store = Store::factory()->rejected()->create();
        $owner = User::findOrFail($store->owner_id);
        $submittedAt = $store->submitted_at;
        $this->travel(1)->hours();

        $this->actingAs($owner)->postJson('/api/vendor/store/resubmit')->assertOk()
            ->assertJsonPath('data.status', 'pending');

        expect($store->fresh()->submitted_at)->toEqual(now());
        expect($store->fresh()->submitted_at)->not->toEqual($submittedAt);
        expect(StoreStatusChange::query()->where('store_id', $store->id)->where('from_status', 'rejected')->where('to_status', 'pending')->count())->toBe(1);

        $change = StoreStatusChange::query()->where('store_id', $store->id)->where('from_status', 'rejected')->where('to_status', 'pending')->sole();
        expect($change->actor_type->value)->toBe('vendor');
        expect($change->actor_id)->toBe($owner->id);
    });

    it('rejects a non-rejected store with an illegal transition', function () {
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->postJson('/api/vendor/store/resubmit')->assertStatus(409)
            ->assertJsonPath('code', 'ILLEGAL_TRANSITION');
    });

    it('limits resubmission to three attempts in the configured window', function () {
        $store = Store::factory()->rejected()->create();
        $owner = User::findOrFail($store->owner_id);

        foreach ([1, 2, 3] as $attempt) {
            StoreStatusChange::factory()->create([
                'store_id' => $store->id,
                'from_status' => 'rejected',
                'to_status' => 'pending',
                'actor_type' => 'vendor',
                'actor_id' => $owner->id,
                'created_at' => now()->subHours($attempt),
            ]);
        }

        $originalAttributes = $store->fresh()->getAttributes();
        $historyCount = StoreStatusChange::query()->where('store_id', $store->id)->count();

        $this->actingAs($owner)->postJson('/api/vendor/store/resubmit')->assertStatus(429)
            ->assertJsonPath('code', 'RESUBMIT_LIMIT_REACHED');

        expect($store->fresh()->getAttributes())->toBe($originalAttributes);
        expect(StoreStatusChange::query()->where('store_id', $store->id)->count())->toBe($historyCount);
    });

    it('allows a resubmission below the limit or with earlier attempts just outside the window', function (array $minutesAgo) {
        $store = Store::factory()->rejected()->create();

        foreach ($minutesAgo as $minutes) {
            StoreStatusChange::factory()->create([
                'store_id' => $store->id,
                'from_status' => 'rejected',
                'to_status' => 'pending',
                'created_at' => now()->subMinutes($minutes),
            ]);
        }

        $this->actingAs(User::findOrFail($store->owner_id))->postJson('/api/vendor/store/resubmit')->assertOk();
    })->with([
        'two attempts inside the window' => [[60, 120]],
        'three attempts just outside the window' => [[24 * 60 + 1, 24 * 60 + 2, 24 * 60 + 3]],
    ]);

    it('blocks writes to suspended stores', function () {
        $store = Store::factory()->suspended()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->postJson('/api/vendor/store/resubmit')->assertForbidden()
            ->assertJsonPath('code', 'STORE_NOT_WRITABLE');
    });
});
