<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Cart\Models\CartMerge;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Laravel\Sanctum\Sanctum;

/*
 * `POST /api/cart/merge` (FR-021, US-CART-02): the guest cart joins the account cart at login, and
 * every change is reported.
 */

describe('US1 FR-021 US-CART-02 cart merge', function () {
    it('AC2 sums the quantities of a variant that is in both carts and adds new ones', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $inBoth = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(20)->create();
        $guestOnly = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(20)->create();
        CartItem::factory()->for($shopper)->create(['variant_id' => $inBoth->id, 'quantity' => 2]);
        Sanctum::actingAs($shopper);

        $this->postJson('/api/cart/merge', ['items' => [
            ['variant_id' => $inBoth->id, 'quantity' => 3],
            ['variant_id' => $guestOnly->id, 'quantity' => 1],
        ]])
            ->assertOk()
            ->assertJsonPath('data.adjustments', [])
            ->assertJsonPath('data.item_count', 6);

        $this->assertDatabaseCount('cart_items', 2);
        $this->assertDatabaseHas('cart_items', ['user_id' => $shopper->id, 'store_id' => $store->id, 'variant_id' => $inBoth->id, 'quantity' => 5]);
        $this->assertDatabaseHas('cart_items', ['user_id' => $shopper->id, 'store_id' => $store->id, 'variant_id' => $guestOnly->id, 'quantity' => 1]);
    });

    it('AC2 caps the sum and reports quantity_reduced', function (int $stock, int $cappedAt) {
        $shopper = User::factory()->create();
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock($stock)->create();
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 6]);
        Sanctum::actingAs($shopper);

        $this->postJson('/api/cart/merge', ['items' => [['variant_id' => $variant->id, 'quantity' => 6]]])
            ->assertOk()
            ->assertJsonPath('data.adjustments', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'type' => 'quantity_reduced', 'from' => 12, 'to' => $cappedAt]])
            ->assertJsonPath('data.stores.0.items.0.quantity', $cappedAt);

        $this->assertDatabaseHas('cart_items', ['user_id' => $shopper->id, 'variant_id' => $variant->id, 'quantity' => $cappedAt]);
    })->with([
        'at the available stock' => [4, 4],
        'at 10 per variant' => [50, 10],
    ]);

    it('AC2 drops what cannot be bought and says why', function (Closure $makeVariant, string $adjustmentType) {
        $shopper = User::factory()->create();
        $variant = $makeVariant();
        Sanctum::actingAs($shopper);

        $this->postJson('/api/cart/merge', ['items' => [['variant_id' => $variant->id, 'quantity' => 2]]])
            ->assertOk()
            ->assertJsonPath('data.stores', [])
            ->assertJsonPath('data.adjustments', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'type' => $adjustmentType, 'from' => 2, 'to' => 0]]);

        $this->assertDatabaseEmpty('cart_items');
    })->with([
        'archived variant' => [fn (): ProductVariant => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(5)->archived()->create(), 'removed_unavailable'],
        'sold-out variant' => [fn (): ProductVariant => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(3)->withReserved(3)->create(), 'removed_unavailable'],
        'suspended store' => [fn (): ProductVariant => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->suspended())->active())->withStock(5)->create(), 'removed_store_unavailable'],
    ]);

    it('returns the account cart unchanged for an empty guest cart', function () {
        $shopper = User::factory()->create();
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(5)->create();
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 2]);
        Sanctum::actingAs($shopper);

        $this->postJson('/api/cart/merge', ['items' => []])
            ->assertOk()
            ->assertJsonPath('data.item_count', 2);
    });

    it('adds the quantities once when a merge_id is sent again, without repeating its adjustments', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $plentiful = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(20)->create();
        $scarce = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(4)->create();
        $merge = ['merge_id' => '0b9f3a52-6f0e-4d51-9a53-5f0c6f1f7a11', 'items' => [
            ['variant_id' => $plentiful->id, 'quantity' => 2],
            ['variant_id' => $scarce->id, 'quantity' => 6],
        ]];
        Sanctum::actingAs($shopper);

        $this->postJson('/api/cart/merge', $merge)
            ->assertOk()
            ->assertJsonCount(1, 'data.adjustments')
            ->assertJsonPath('data.item_count', 6);
        $this->postJson('/api/cart/merge', $merge)
            ->assertOk()
            ->assertJsonPath('data.adjustments', [])
            ->assertJsonPath('data.item_count', 6);

        expect($shopper->cartItems()->pluck('quantity', 'variant_id')->all())->toEqual([$plentiful->id => 2, $scarce->id => 4]);
    });

    it('adds the quantities again for another merge_id or for none', function (?string $firstId, ?string $secondId) {
        $shopper = User::factory()->create();
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(20)->create();
        $items = [['variant_id' => $variant->id, 'quantity' => 2]];
        Sanctum::actingAs($shopper);

        $this->postJson('/api/cart/merge', ['merge_id' => $firstId, 'items' => $items])->assertOk();
        $this->postJson('/api/cart/merge', ['merge_id' => $secondId, 'items' => $items])->assertOk();

        expect($shopper->cartItems()->sole()->quantity)->toBe(4);
    })->with([
        'two ids' => ['0b9f3a52-6f0e-4d51-9a53-5f0c6f1f7a11', '7c1d2e90-1b7a-4c0e-8f39-2a6b1d9e4c22'],
        'no id' => [null, null],
    ]);

    it('merges the same merge_id for two different users', function () {
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(20)->create();
        $merge = ['merge_id' => '0b9f3a52-6f0e-4d51-9a53-5f0c6f1f7a11', 'items' => [['variant_id' => $variant->id, 'quantity' => 2]]];

        foreach (User::factory()->count(2)->create() as $shopper) {
            Sanctum::actingAs($shopper);
            $this->postJson('/api/cart/merge', $merge)->assertOk()->assertJsonPath('data.item_count', 2);
        }
    });

    it('returns 422 for a merge_id that is not a UUID and keeps the cart', function () {
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(5)->create();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/cart/merge', ['merge_id' => 'not-a-uuid', 'items' => [['variant_id' => $variant->id, 'quantity' => 1]]])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('merge_id');

        $this->assertDatabaseEmpty('cart_items');
    });

    it('prunes only the merge ids older than 30 days', function () {
        CartMerge::factory()->create(['created_at' => now()->subDays(31)]);
        $recent = CartMerge::factory()->create(['created_at' => now()->subDays(29)]);

        $this->artisan('model:prune', ['--model' => [CartMerge::class]])->assertSuccessful();

        expect(CartMerge::query()->pluck('id')->all())->toBe([$recent->id]);
    });

    it('returns 401 without a token', function () {
        $this->postJson('/api/cart/merge', ['items' => []])->assertUnauthorized();
    });
});
