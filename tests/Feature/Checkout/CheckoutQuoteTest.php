<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Laravel\Sanctum\Sanctum;

/*
 * `GET /api/checkout/{storeSlug}/quote` (FR-022): what one store's cart costs, computed by the
 * platform only.
 */

describe('US1 AC3 FR-022 checkout quote', function () {
    it('computes the totals of that store\'s cart, ignoring prices in the request', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(10)->create(['price_cents' => 14000]);
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 2]);
        $otherStoreVariant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(10)->create();
        CartItem::factory()->for($shopper)->create(['variant_id' => $otherStoreVariant->id]);
        Sanctum::actingAs($shopper);

        $this->getJson("/api/checkout/{$store->slug}/quote?subtotal_cents=1&grand_total_cents=1")
            ->assertOk()
            ->assertJsonPath('data.store.slug', $store->slug)
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.variant_id', $variant->id)
            ->assertJsonPath('data.items.0.unit_price_cents', 14000)
            ->assertJsonPath('data.totals', [
                'subtotal_cents' => 28000,
                'discount_cents' => 0,
                'shipping_cents' => 1500,
                'tax_cents' => 3920,
                'grand_total_cents' => 33420,
            ]);
    });

    it('returns 422 CART_EMPTY when nothing from that store can be bought', function (Closure $fillCart) {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $fillCart($shopper, $store);
        Sanctum::actingAs($shopper);

        $this->getJson("/api/checkout/{$store->slug}/quote")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'CART_EMPTY');
    })->with([
        'only another store\'s items' => [fn (User $shopper, Store $store) => CartItem::factory()->for($shopper)->create([
            'variant_id' => ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(5),
        ])],
        'only an archived variant' => [fn (User $shopper, Store $store) => CartItem::factory()->for($shopper)->create([
            'variant_id' => ProductVariant::factory()->for(Product::factory()->for($store)->active())->archived(),
        ])],
    ]);

    it('returns 404 for a store that cannot sell or does not exist', function (Closure $makeSlug, string $code) {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/checkout/'.$makeSlug().'/quote')
            ->assertNotFound()
            ->assertJsonPath('code', $code);
    })->with([
        'suspended store' => [fn (): string => Store::factory()->suspended()->create()->slug, 'STORE_UNAVAILABLE'],
        'unknown store' => [fn (): string => 'no-such-store', 'NOT_FOUND'],
    ]);

    it('returns 401 without a token', function () {
        $this->getJson('/api/checkout/acme/quote')->assertUnauthorized();
    });
});
