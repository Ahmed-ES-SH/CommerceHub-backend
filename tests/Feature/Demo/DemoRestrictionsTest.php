<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;

/*
 * Anyone can sign in as the demo admin, so it may look at everything and change nothing. That a real
 * admin still can is covered by AdminCategoryTest and AdminStoreReviewTest.
 */

function demoAdmin(): User
{
    return User::factory()->platformAdmin()->demo(DemoRole::Admin)->create();
}

describe('US-DEMO-02 AC1 FR-ID-3 the demo admin is read-only', function () {
    it('refuses to create a category', function () {
        $this->actingAs(demoAdmin())
            ->postJson('/api/admin/categories', ['name' => 'Apparel', 'name_ar' => 'ملابس', 'slug' => 'apparel'])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect(Category::query()->count())->toBe(0);
    });

    it('refuses to update a category', function () {
        $category = Category::factory()->create(['name' => 'Apparel']);

        $this->actingAs(demoAdmin())
            ->patchJson("/api/admin/categories/{$category->id}", ['name' => 'Clothing'])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect($category->fresh()->name)->toBe('Apparel');
    });

    it('refuses to delete a category', function () {
        $category = Category::factory()->create();

        $this->actingAs(demoAdmin())
            ->deleteJson("/api/admin/categories/{$category->id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        $this->assertModelExists($category);
    });

    it('refuses to decide on a waiting store', function (string $action, array $payload) {
        $store = Store::factory()->pending()->create();

        $this->actingAs(demoAdmin())
            ->postJson("/api/admin/stores/{$store->id}/{$action}", [
                ...$payload,
                'updated_at' => $store->updated_at->toIso8601String(),
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect($store->fresh()->status)->toBe(StoreStatus::Pending)
            ->and(StoreStatusChange::query()->count())->toBe(0);
    })->with([
        'approve' => ['approve', []],
        'reject' => ['reject', ['reason' => 'Incomplete details']],
    ]);

    it('refuses a change before looking up the record it names', function () {
        $this->actingAs(demoAdmin())
            ->postJson('/api/admin/stores/999999/approve')
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');
    });

    it('still lets the demo admin read', function () {
        $this->actingAs(demoAdmin())->getJson('/api/admin/categories')->assertOk();
    });

    it('gives a demo login that is not an admin the plain 403', function () {
        $this->actingAs(User::factory()->demo(DemoRole::Vendor)->create())
            ->postJson('/api/admin/categories')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('gives a guest 401', function () {
        $this->postJson('/api/admin/categories')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});
