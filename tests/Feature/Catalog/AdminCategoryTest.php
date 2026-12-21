<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;

describe('US3 AC7 FR-014 admin categories', function () {
    it('creates a root category', function () {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->postJson('/api/admin/categories', ['name' => 'Apparel', 'name_ar' => 'ملابس', 'slug' => 'apparel'])->assertCreated()
            ->assertJsonPath('data.name', 'Apparel')
            ->assertJsonPath('data.slug', 'apparel')
            ->assertJsonPath('data.parent_id', null)
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('categories', ['name' => 'Apparel', 'slug' => 'apparel', 'parent_id' => null]);
    });

    it('creates a child category under a root category', function () {
        $admin = User::factory()->platformAdmin()->create();
        $root = Category::factory()->create(['name' => 'Apparel', 'slug' => 'apparel']);

        $this->actingAs($admin)->postJson('/api/admin/categories', [
            'name' => 'Shirts',
            'name_ar' => 'قمصان',
            'slug' => 'shirts',
            'parent_id' => $root->id,
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Shirts')
            ->assertJsonPath('data.parent_id', $root->id);

        $this->assertDatabaseHas('categories', ['name' => 'Shirts', 'slug' => 'shirts', 'parent_id' => $root->id]);
    });

    it('rejects a third category level', function () {
        $admin = User::factory()->platformAdmin()->create();
        $child = Category::factory()->subcategory()->create();

        $this->actingAs($admin)->postJson('/api/admin/categories', [
            'name' => 'T-shirts',
            'name_ar' => 'تيشيرتات',
            'slug' => 't-shirts',
            'parent_id' => $child->id,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonStructure(['code', 'message', 'errors']);

        $this->assertDatabaseMissing('categories', ['slug' => 't-shirts']);
    });

    it('rejects moving a category with subcategories under another category', function () {
        $admin = User::factory()->platformAdmin()->create();
        $child = Category::factory()->subcategory()->create();
        $otherRoot = Category::factory()->create();

        $this->actingAs($admin)->patchJson("/api/admin/categories/{$child->parent_id}", ['parent_id' => $otherRoot->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');

        $this->assertDatabaseHas('categories', ['id' => $child->parent_id, 'parent_id' => null]);
    });

    it('rejects a duplicate category slug', function () {
        $admin = User::factory()->platformAdmin()->create();
        Category::factory()->create(['name' => 'Apparel', 'slug' => 'apparel']);

        $this->actingAs($admin)->postJson('/api/admin/categories', ['name' => 'Footwear', 'name_ar' => 'أحذية', 'slug' => 'apparel'])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('slug');
    });

    it('rejects a duplicate sibling category name', function () {
        $admin = User::factory()->platformAdmin()->create();
        $root = Category::factory()->create(['name' => 'Apparel', 'slug' => 'apparel']);
        Category::factory()->create(['parent_id' => $root->id, 'name' => 'Shirts', 'slug' => 'shirts']);

        $this->actingAs($admin)->postJson('/api/admin/categories', [
            'name' => 'Shirts',
            'name_ar' => 'قمصان',
            'slug' => 'shirts-second',
            'parent_id' => $root->id,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
    });

    it('rejects a duplicate root category name', function () {
        $admin = User::factory()->platformAdmin()->create();
        Category::factory()->create(['name' => 'Apparel', 'slug' => 'apparel']);

        $this->actingAs($admin)->postJson('/api/admin/categories', ['name' => 'Apparel', 'name_ar' => 'ملابس', 'slug' => 'apparel-second'])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
    });

    it('updates a category name and active flag', function () {
        $admin = User::factory()->platformAdmin()->create();
        $category = Category::factory()->create(['name' => 'Apparel', 'slug' => 'apparel', 'is_active' => true]);

        $this->actingAs($admin)->patchJson("/api/admin/categories/{$category->id}", [
            'name' => 'Clothing',
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.name', 'Clothing')
            ->assertJsonPath('data.is_active', false);

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'name' => 'Clothing', 'is_active' => false]);
    });

    it('returns not found when updating an unknown category', function () {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->patchJson('/api/admin/categories/999999', ['name' => 'Clothing'])->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('deletes an unused category', function () {
        $admin = User::factory()->platformAdmin()->create();
        $category = Category::factory()->create();

        $this->actingAs($admin)->deleteJson("/api/admin/categories/{$category->id}")->assertNoContent();

        $this->assertDatabaseMissing('categories', ['id' => $category->id]);
    });

    it('refuses to delete a category used by a product', function () {
        $admin = User::factory()->platformAdmin()->create();
        $category = Category::factory()->subcategory()->create();
        Product::factory()->create(['category_id' => $category->id]);

        $this->actingAs($admin)->deleteJson("/api/admin/categories/{$category->id}")->assertStatus(409);

        $this->assertDatabaseHas('categories', ['id' => $category->id]);
    });

    it('refuses to delete a category that has children', function () {
        $admin = User::factory()->platformAdmin()->create();
        $root = Category::factory()->create();
        Category::factory()->create(['parent_id' => $root->id]);

        $this->actingAs($admin)->deleteJson("/api/admin/categories/{$root->id}")->assertStatus(409);

        $this->assertDatabaseHas('categories', ['id' => $root->id]);
    });

    it('returns the category tree including inactive categories', function () {
        $admin = User::factory()->platformAdmin()->create();
        $root = Category::factory()->create(['name' => 'Apparel', 'slug' => 'apparel']);
        $child = Category::factory()->create([
            'parent_id' => $root->id,
            'name' => 'Clearance',
            'slug' => 'clearance',
            'is_active' => false,
        ]);

        $response = $this->actingAs($admin)->getJson('/api/admin/categories')->assertOk();

        $rootPayload = collect($response->json('data'))->firstWhere('id', $root->id);

        expect($rootPayload)->not->toBeNull();

        $childPayload = collect($rootPayload['children'] ?? [])->firstWhere('id', $child->id);

        expect($childPayload)->not->toBeNull()
            ->and($childPayload['is_active'])->toBeFalse();
    });

    it('forbids non-admins from creating, updating and deleting categories', function (bool $ownsStore) {
        $user = User::factory()->create();
        if ($ownsStore) {
            Store::factory()->active()->create(['owner_id' => $user->id]);
        }
        $category = Category::factory()->create();

        $this->actingAs($user)->postJson('/api/admin/categories', ['name' => 'Blocked', 'slug' => 'blocked'])->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
        $this->actingAs($user)->patchJson("/api/admin/categories/{$category->id}", ['name' => 'Blocked'])->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
        $this->actingAs($user)->deleteJson("/api/admin/categories/{$category->id}")->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    })->with(['vendor' => [true], 'customer' => [false]]);

    it('rejects turning a subcategory with products into a top-level category', function () {
        $admin = User::factory()->platformAdmin()->create();
        $subcategory = Category::factory()->subcategory()->create();
        Product::factory()->create(['category_id' => $subcategory->id]);

        $this->actingAs($admin)->patchJson("/api/admin/categories/{$subcategory->id}", ['parent_id' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('parent_id');

        expect($subcategory->fresh()->parent_id)->not->toBeNull();
    });

    it('rejects a category without an Arabic name', function (array $payload) {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->postJson('/api/admin/categories', ['name' => 'Apparel', 'slug' => 'apparel', ...$payload])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name_ar');

        $this->assertDatabaseMissing('categories', ['slug' => 'apparel']);
    })->with([
        'missing' => [[]],
        'without Arabic letters' => [['name_ar' => 'Clothing']],
    ]);

    it('rejects a duplicate sibling Arabic name', function () {
        $admin = User::factory()->platformAdmin()->create();
        $root = Category::factory()->create(['name' => 'Apparel', 'name_ar' => 'ملابس', 'slug' => 'apparel']);
        Category::factory()->create(['parent_id' => $root->id, 'name' => 'Shirts', 'name_ar' => 'قمصان', 'slug' => 'shirts']);

        $this->actingAs($admin)->postJson('/api/admin/categories', [
            'name' => 'Tops',
            'name_ar' => 'قمصان',
            'slug' => 'tops',
            'parent_id' => $root->id,
        ])->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name_ar');

        $this->assertDatabaseMissing('categories', ['slug' => 'tops']);
    });

    it('places a new category after its siblings', function () {
        $admin = User::factory()->platformAdmin()->create();
        $root = Category::factory()->create();
        Category::factory()->create(['parent_id' => $root->id, 'sort_order' => 1]);
        Category::factory()->create(['parent_id' => $root->id, 'sort_order' => 4]);

        $this->actingAs($admin)->postJson('/api/admin/categories', [
            'name' => 'Shirts',
            'name_ar' => 'قمصان',
            'slug' => 'shirts',
            'parent_id' => $root->id,
        ])->assertCreated()
            ->assertJsonPath('data.sort_order', 5);

        $this->assertDatabaseHas('categories', ['slug' => 'shirts', 'sort_order' => 5]);
    });

    it('places a moved category last in its new place', function () {
        $admin = User::factory()->platformAdmin()->create();
        $fromRoot = Category::factory()->create();
        $toRoot = Category::factory()->create();
        $category = Category::factory()->create(['parent_id' => $fromRoot->id, 'sort_order' => 2]);
        Category::factory()->create(['parent_id' => $toRoot->id, 'sort_order' => 3]);

        $this->actingAs($admin)->patchJson("/api/admin/categories/{$category->id}", ['parent_id' => $toRoot->id])
            ->assertOk()
            ->assertJsonPath('data.sort_order', 4);

        $this->assertDatabaseHas('categories', ['id' => $category->id, 'parent_id' => $toRoot->id, 'sort_order' => 4]);
    });

    it('counts active products in the category tree and sums them on the main category', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->sellable()->create();
        $root = Category::factory()->create();
        $first = Category::factory()->create(['parent_id' => $root->id]);
        $second = Category::factory()->create(['parent_id' => $root->id]);
        Product::factory()->for($store)->active()->create(['category_id' => $first->id]);
        Product::factory()->for($store)->active()->create(['category_id' => $second->id]);

        $response = $this->actingAs($admin)->getJson('/api/admin/categories')->assertOk();
        $rootPayload = collect($response->json('data'))->firstWhere('id', $root->id);
        $children = collect($rootPayload['children'])->keyBy('id');

        expect($rootPayload['product_count'])->toBe(2)
            ->and($children[$first->id]['product_count'])->toBe(1)
            ->and($children[$second->id]['product_count'])->toBe(1);
    });

    it('reports no listed products but usage for a category with only a draft product', function () {
        $admin = User::factory()->platformAdmin()->create();
        $root = Category::factory()->create();
        $child = Category::factory()->create(['parent_id' => $root->id]);
        Product::factory()->create(['category_id' => $child->id]);

        $response = $this->actingAs($admin)->getJson('/api/admin/categories')->assertOk();
        $rootPayload = collect($response->json('data'))->firstWhere('id', $root->id);
        $childPayload = collect($rootPayload['children'])->firstWhere('id', $child->id);

        expect($childPayload['product_count'])->toBe(0)
            ->and($childPayload['has_products'])->toBeTrue();
    });
});
