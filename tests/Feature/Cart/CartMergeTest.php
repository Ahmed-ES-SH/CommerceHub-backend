<?php

use App\Domain\Cart\Models\CartItem;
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
            ->assertJsonPath('data.adjustments', [['variant_id' => $variant->id, 'type' => 'quantity_reduced', 'from' => 12, 'to' => $cappedAt]])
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
            ->assertJsonPath('data.adjustments', [['variant_id' => $variant->id, 'type' => $adjustmentType, 'from' => 2, 'to' => 0]]);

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

    it('returns 401 without a token', function () {
        $this->postJson('/api/cart/merge', ['items' => []])->assertUnauthorized();
    });
});
