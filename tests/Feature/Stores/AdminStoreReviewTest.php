<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;

describe('US-STORE-02 FR-006 admin review', function () {
    it('approves a pending store and records the reviewing admin', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/approve")->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.owner.id', $store->owner_id)
            ->assertJsonPath('data.reviewed_by', $admin->id);
    });

    it('rejects a pending store with a reason', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/reject", ['reason' => 'Incomplete details'])->assertOk()
            ->assertJsonPath('data.status', 'rejected')
            ->assertJsonPath('data.rejection_reason', 'Incomplete details');
    });

    it('validates rejection reason', function (array $payload) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/reject", $payload)->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('reason');
    })->with([
        'missing reason' => [[]],
        'reason over 1000 chars' => [['reason' => str_repeat('x', 1001)]],
    ]);

    it('rejects an illegal approval transition', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->rejected()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/approve")->assertStatus(409)
            ->assertJsonPath('code', 'ILLEGAL_TRANSITION');
    });

    it('forbids a non-admin from reviewing a store', function () {
        $user = User::factory()->create();
        $store = Store::factory()->pending()->create();

        $this->actingAs($user)->postJson("/api/admin/stores/{$store->id}/approve")->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('returns not found for an unknown store', function () {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->postJson('/api/admin/stores/999999/approve')->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});
