<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

describe('US-STORE-02 FR-006 admin review', function () {
    it('approves a pending store and records the reviewing admin', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/approve", [
            'updated_at' => $store->updated_at->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.owner.id', $store->owner_id)
            ->assertJsonPath('data.history.0.actor', ['kind' => 'admin', 'name' => $admin->name]);

        expect($store->fresh()->reviewed_by)->toBe($admin->id);
    });

    it('rejects a pending store with a reason', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/reject", [
            'reason' => 'Incomplete details',
            'updated_at' => $store->updated_at->toIso8601String(),
        ])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Incomplete details');
    });

    it('answers a decision with the same shape as the store details', function (string $action, array $payload) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $decided = $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/{$action}", [
            ...$payload,
            'updated_at' => $store->updated_at->toIso8601String(),
        ])->assertOk();

        expect($decided->json('data'))->toEqual($this->getJson("/api/admin/stores/{$store->id}")->json('data'));
    })->with([
        'approval' => ['approve', []],
        'rejection' => ['reject', ['reason' => 'Incomplete details']],
    ]);

    it('validates rejection reason', function (array $payload) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/reject", $payload)->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('reason')
            ->assertJsonMissingValidationErrors('updated_at');
    })->with([
        'missing reason' => [['updated_at' => '2026-12-09T12:00:00+00:00']],
        'reason over 1000 chars' => [['reason' => str_repeat('x', 1001), 'updated_at' => '2026-12-09T12:00:00+00:00']],
    ]);

    it('rejects an illegal approval transition', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->rejected()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/approve", [
            'updated_at' => $store->updated_at->toIso8601String(),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'ILLEGAL_TRANSITION');
    });

    it('refuses a store that changed after the admin read it', function (string $action, array $payload) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();
        $readAt = Carbon::parse($store->updated_at->toIso8601String())->subMinute()->toIso8601String();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/{$action}", [
            ...$payload,
            'updated_at' => $readAt,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'STORE_CHANGED');

        expect($store->fresh()->status->value)->toBe('pending')
            ->and(StoreStatusChange::query()->where('store_id', $store->id)->count())->toBe(0);
    })->with([
        'approval' => ['approve', []],
        'rejection' => ['reject', ['reason' => 'Incomplete details']],
    ]);

    it('approves and rejects with the moment the admin read, in another time zone', function (string $action, array $payload) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();
        $readAt = Carbon::parse($store->updated_at->toIso8601String())->setTimezone('Asia/Baghdad')->toIso8601String();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/{$action}", [
            ...$payload,
            'updated_at' => $readAt,
        ])->assertOk();

        expect($store->fresh()->status->value)->toBe($action === 'approve' ? 'active' : 'rejected');
    })->with([
        'approval' => ['approve', []],
        'rejection' => ['reject', ['reason' => 'Incomplete details']],
    ]);

    it('detects a store edited between the read and the approval', function () {
        Queue::fake([RevalidateStorefront::class]);
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();
        $readAt = $store->updated_at->toIso8601String();

        $this->travel(1)->minutes();
        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Edited'])->assertOk();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/approve", [
            'updated_at' => $readAt,
        ])->assertStatus(409)
            ->assertJsonPath('code', 'STORE_CHANGED');

        expect($store->fresh()->status->value)->toBe('pending');
    });

    it('reports an illegal transition before a changed store', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->active()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/approve", [
            'updated_at' => Carbon::parse($store->updated_at->toIso8601String())->subMinute()->toIso8601String(),
        ])->assertStatus(409)
            ->assertJsonPath('code', 'ILLEGAL_TRANSITION');
    });

    it('requires the moment the admin read', function (string $action, array $payload) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/{$action}", $payload)->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('updated_at');
    })->with([
        'approval without a moment' => ['approve', []],
        'approval with an invalid moment' => ['approve', ['updated_at' => 'not-a-date']],
        'rejection without a moment' => ['reject', ['reason' => 'Incomplete details']],
        'rejection with an invalid moment' => ['reject', ['reason' => 'Incomplete details', 'updated_at' => 'not-a-date']],
    ]);

    it('forbids a non-admin from reviewing a store', function (string $action) {
        $user = User::factory()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($user)->postJson("/api/admin/stores/{$store->id}/{$action}")->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    })->with(['approve', 'reject']);

    it('returns not found for an unknown store', function () {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->postJson('/api/admin/stores/999999/approve', [
            'updated_at' => '2026-12-09T12:00:00+00:00',
        ])->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});
