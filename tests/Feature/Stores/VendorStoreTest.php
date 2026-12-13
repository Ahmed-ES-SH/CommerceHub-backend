<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('US-STORE-03 FR-006 vendor store', function () {
    it('returns exactly the vendor store contract keys', function () {
        $store = Store::factory()->pending()->create();
        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/store')->assertOk();

        expect(array_keys($response->json('data')))->toBe([
            'id', 'slug', 'name', 'description', 'status', 'rejection_reason', 'submitted_at', 'reviewed_at',
            'logo', 'initials', 'theme', 'can_sell', 'is_writable',
        ]);
    });

    it('updates details in the database and queues both revalidations', function () {
        Queue::fake([RevalidateStorefront::class]);
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Changed', 'description' => 'New description'])->assertOk()
            ->assertJsonPath('data.name', 'Changed');

        $this->assertDatabaseHas('stores', ['id' => $store->id, 'name' => 'Changed', 'description' => 'New description']);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home');
    });

    it('does not queue revalidations when details are unchanged', function () {
        Queue::fake([RevalidateStorefront::class]);
        $store = Store::factory()->pending()->create(['name' => 'Same', 'description' => 'Same description']);

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Same', 'description' => 'Same description'])->assertOk();

        Queue::assertNothingPushed();
    });

    it('updates a store that is pending and one that is rejected', function (string $state) {
        $store = Store::factory()->{$state}()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Changed'])->assertOk()
            ->assertJsonPath('data.name', 'Changed');

        expect($store->fresh()->name)->toBe('Changed');
    })->with(['pending', 'rejected']);

    it('leaves the description alone when only the name is sent', function () {
        $store = Store::factory()->pending()->create(['description' => 'Original description']);

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Changed'])->assertOk()
            ->assertJsonPath('data.name', 'Changed')
            ->assertJsonPath('data.description', 'Original description');

        expect($store->fresh()->description)->toBe('Original description');
    });

    it('ignores a slug sent with the update', function () {
        $store = Store::factory()->pending()->create();
        $originalSlug = $store->slug;

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', [
            'name' => 'Changed',
            'slug' => 'another-slug',
        ])->assertOk();

        expect($store->fresh()->slug)->toBe($originalSlug);
    });

    it('validates update fields', function () {
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => str_repeat('x', 21)])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
    });

    it('rejects a description that is empty or null', function (mixed $description) {
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['description' => $description])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('description');
    })->with([
        'null' => [null],
        'blank' => ['   '],
    ]);

    it('rejects a name that is empty or null', function (mixed $name) {
        $store = Store::factory()->pending()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => $name])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
    })->with([
        'null' => [null],
        'blank' => ['   '],
    ]);

    it('rejects a description longer than the store limit', function () {
        $store = Store::factory()->pending()->create();
        $description = str_repeat('متجِر', 400).'أ';

        expect(mb_strlen($description))->toBe(2001);

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['description' => $description])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('description');
    });

    it('returns status history newest first', function () {
        $store = Store::factory()->rejected()->create();
        StoreStatusChange::factory()->create([
            'store_id' => $store->id,
            'from_status' => 'pending',
            'to_status' => 'rejected',
            'actor_type' => 'admin',
            'created_at' => now()->subMinute(),
        ]);
        StoreStatusChange::factory()->create([
            'store_id' => $store->id,
            'from_status' => 'rejected',
            'to_status' => 'pending',
            'actor_type' => 'vendor',
            'created_at' => now(),
        ]);

        $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/store/history')->assertOk()
            ->assertJsonPath('data.0.from', 'rejected')
            ->assertJsonPath('data.0.to', 'pending')
            ->assertJsonStructure(['data' => [['from', 'to', 'actor_type', 'reason', 'at']]]);
    });

    it('forbids a user without a store from the vendor endpoint', function () {
        $this->actingAs(User::factory()->create())->getJson('/api/vendor/store')->assertForbidden();
    });

    it('blocks mutations to suspended stores', function () {
        $store = Store::factory()->suspended()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->patchJson('/api/vendor/store', ['name' => 'Nope'])->assertForbidden()
            ->assertJsonPath('code', 'STORE_NOT_WRITABLE');
    });
});
