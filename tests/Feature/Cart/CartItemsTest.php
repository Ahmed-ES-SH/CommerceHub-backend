<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use Laravel\Sanctum\Sanctum;

/*
 * The account cart (US-CART-03): read grouped by store, set a quantity, remove a line. Every
 * query is scoped to the signed-in shopper.
 */

function purchasableVariant(int $stock, ?Store $store = null): ProductVariant
{
    return ProductVariant::factory()
        ->for(Product::factory()->for($store ?? Store::factory()->sellable())->active())
        ->withStock($stock)
        ->create();
}

describe('US1 US-CART-03 account cart', function () {
    it('returns only the shopper\'s own lines, grouped by store', function () {
        $shopper = User::factory()->create();
        $first = purchasableVariant(5);
        $second = purchasableVariant(5);
        CartItem::factory()->for($shopper)->create(['variant_id' => $first->id, 'quantity' => 2]);
        CartItem::factory()->for($shopper)->create(['variant_id' => $second->id, 'quantity' => 1]);
        CartItem::factory()->create(['variant_id' => $first->id, 'quantity' => 4]);
        Sanctum::actingAs($shopper);

        $this->getJson('/api/cart')
            ->assertOk()
            ->assertJsonCount(2, 'data.stores')
            ->assertJsonPath('data.stores.0.store.id', $first->store_id)
            ->assertJsonPath('data.stores.0.items.0.quantity', 2)
            ->assertJsonPath('data.stores.1.store.id', $second->store_id)
            ->assertJsonPath('data.item_count', 3);
    });

    it('sets the quantity of a line, adding it when it is not in the cart yet', function () {
        $shopper = User::factory()->create();
        $variant = purchasableVariant(5);
        Sanctum::actingAs($shopper);

        $this->putJson("/api/cart/items/{$variant->id}", ['quantity' => 2])->assertOk()->assertJsonPath('data.item_count', 2);
        $this->putJson("/api/cart/items/{$variant->id}", ['quantity' => 3])->assertOk()->assertJsonPath('data.item_count', 3);

        expect(CartItem::query()->sole())
            ->user_id->toBe($shopper->id)
            ->store_id->toBe($variant->store_id)
            ->quantity->toBe(3);
    });

    it('caps the quantity at availability and reports it', function () {
        $variant = purchasableVariant(4);
        Sanctum::actingAs(User::factory()->create());

        $this->putJson("/api/cart/items/{$variant->id}", ['quantity' => 9])
            ->assertOk()
            ->assertJsonPath('data.adjustments', [['variant_id' => $variant->id, 'product_name' => $variant->product->name, 'type' => 'quantity_reduced', 'from' => 9, 'to' => 4]])
            ->assertJsonPath('data.stores.0.items.0.quantity', 4);
    });

    it('AC5 counts the units held by the shopper\'s own pending order as available to them', function () {
        $shopper = User::factory()->create();
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())
            ->withStock(3)->withReserved(3)->create();
        $order = Order::factory()->for($shopper)->create(['store_id' => $variant->store_id]);
        OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => 3]);
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 3]);
        Sanctum::actingAs($shopper);

        $this->putJson("/api/cart/items/{$variant->id}", ['quantity' => 2])
            ->assertOk()
            ->assertJsonPath('data.stores.0.items.0.quantity', 2)
            ->assertJsonPath('data.stores.0.items.0.available', 3);
    });

    it('returns 422 INSUFFICIENT_STOCK for a sold-out variant and keeps the cart', function () {
        $shopper = User::factory()->create();
        $variant = purchasableVariant(0);
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 2]);
        Sanctum::actingAs($shopper);

        $this->putJson("/api/cart/items/{$variant->id}", ['quantity' => 1])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('details.variant_ids', [$variant->id]);

        expect(CartItem::query()->sole()->quantity)->toBe(2);
    });

    it('returns 404 when the variant cannot be bought', function (Closure $makeVariantId, string $code) {
        Sanctum::actingAs(User::factory()->create());

        $this->putJson('/api/cart/items/'.$makeVariantId(), ['quantity' => 1])
            ->assertNotFound()
            ->assertJsonPath('code', $code);

        $this->assertDatabaseEmpty('cart_items');
    })->with([
        'unknown variant' => [fn (): int => 999999999, 'NOT_FOUND'],
        'draft product' => [fn (): int => ProductVariant::factory()->withStock(5)->create()->id, 'NOT_FOUND'],
        'suspended store' => [fn (): int => purchasableVariant(5, Store::factory()->suspended()->create())->id, 'STORE_UNAVAILABLE'],
    ]);

    it('returns 422 for a quantity outside 1 to 10', function (int $quantity) {
        $variant = purchasableVariant(50);
        Sanctum::actingAs(User::factory()->create());

        $this->putJson("/api/cart/items/{$variant->id}", ['quantity' => $quantity])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');
    })->with([0, 11]);

    it('removes only the shopper\'s own line', function () {
        $shopper = User::factory()->create();
        $variant = purchasableVariant(5);
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id]);
        $otherLine = CartItem::factory()->create(['variant_id' => $variant->id]);
        Sanctum::actingAs($shopper);

        $this->deleteJson("/api/cart/items/{$variant->id}")->assertOk()->assertJsonPath('data.stores', []);

        expect(CartItem::query()->pluck('id')->all())->toBe([$otherLine->id]);
    });

    it('returns 401 without a token', function (string $method, string $uri) {
        $this->json($method, $uri)->assertUnauthorized();
    })->with([
        'read' => ['GET', '/api/cart'],
        'set' => ['PUT', '/api/cart/items/1'],
        'remove' => ['DELETE', '/api/cart/items/1'],
    ]);
});
