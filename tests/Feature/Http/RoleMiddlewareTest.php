<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Http\Middleware\EnsureStoreWritable;
use Illuminate\Support\Facades\Route;

/*
 * Role gates for the vendor and admin groups (FR-002, FR-008). Test-only routes use the real
 * middleware stacks; the real fulfillment and cancel routes are checked in US5/US6.
 */

beforeEach(function () {
    Route::middleware(['api', 'auth:sanctum', 'vendor', 'store.writable'])->prefix('api/_test/vendor')->group(function () {
        Route::get('store', fn (Store $store) => ['store_id' => $store->id]);
        Route::post('mutation', fn () => response()->noContent());
        Route::post('exempt-mutation', fn () => response()->noContent())->withoutMiddleware(EnsureStoreWritable::class);
    });

    Route::middleware(['api', 'auth:sanctum', 'admin'])->get('api/_test/admin', fn () => response()->noContent());
});

describe('FR-002 role middleware', function () {
    it('forbids vendor routes to a user without a store', function () {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/_test/vendor/store')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('resolves the vendor store from the authenticated user', function () {
        $store = Store::factory()->active()->create();

        $this->actingAs($store->owner)
            ->getJson('/api/_test/vendor/store')
            ->assertOk()
            ->assertExactJson(['store_id' => $store->id]);
    });

    it('forbids admin routes to a user who is not a platform admin', function () {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/_test/admin')
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('lets a platform admin through', function () {
        $this->actingAs(User::factory()->platformAdmin()->create())
            ->getJson('/api/_test/admin')
            ->assertNoContent();
    });
});

describe('FR-008 suspended stores are read-only', function () {
    it('blocks a mutation by a suspended store with STORE_NOT_WRITABLE', function () {
        $store = Store::factory()->suspended()->create();

        $this->actingAs($store->owner)
            ->postJson('/api/_test/vendor/mutation')
            ->assertStatus(403)
            ->assertJsonPath('code', 'STORE_NOT_WRITABLE');
    });

    it('still lets a suspended store read', function () {
        $store = Store::factory()->suspended()->create();

        $this->actingAs($store->owner)->getJson('/api/_test/vendor/store')->assertOk();
    });

    it('still allows a mutation on a route exempt from EnsureStoreWritable', function () {
        $store = Store::factory()->suspended()->create();

        $this->actingAs($store->owner)->postJson('/api/_test/vendor/exempt-mutation')->assertNoContent();
    });

    it('allows mutations by an active store', function () {
        $store = Store::factory()->active()->create();

        $this->actingAs($store->owner)->postJson('/api/_test/vendor/mutation')->assertNoContent();
    });
});
