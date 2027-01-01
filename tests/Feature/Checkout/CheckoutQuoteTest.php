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
        $variant = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(10)->create(['price_cents' => 14000, 'compare_at_price_cents' => 16000]);
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 2]);
        $otherStoreVariant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(10)->create();
        CartItem::factory()->for($shopper)->create(['variant_id' => $otherStoreVariant->id]);
        Sanctum::actingAs($shopper);

        $this->getJson("/api/checkout/{$store->slug}/quote?subtotal_cents=1&grand_total_cents=1")
            ->assertOk()
            ->assertJsonPath('data.store', ['id' => $store->id, 'slug' => $store->slug, 'name' => $store->name, 'can_sell' => true, 'is_demo' => false])
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.variant_id', $variant->id)
            ->assertJsonPath('data.items.0.unit_price_cents', 14000)
            ->assertJsonPath('data.items.0.product_slug', $variant->product->slug)
            ->assertJsonPath('data.items.0.compare_at_price_cents', 16000)
            ->assertJsonPath('data.totals', [
                'subtotal_cents' => 28000,
                'discount_cents' => 0,
                'shipping_cents' => 1500,
                'tax_cents' => 3920,
                'grand_total_cents' => 33420,
            ]);
    });

    it('says that the store is the demo store', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create(['is_demo' => true]);
        variantInCartOf($shopper, $store, stock: 10, quantity: 1);
        Sanctum::actingAs($shopper);

        $this->getJson("/api/checkout/{$store->slug}/quote")->assertOk()->assertJsonPath('data.store.is_demo', true);
    });

    it('prices the whole saved quantity, unlike the cart, when less is available', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(3)->create(['price_cents' => 1000]);
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 5]);
        Sanctum::actingAs($shopper);

        $this->getJson('/api/cart')->assertOk()->assertJsonPath('data.stores.0.subtotal_cents', 3000);
        $this->getJson("/api/checkout/{$store->slug}/quote")->assertOk()->assertJsonPath('data.totals.subtotal_cents', 5000);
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

    it('FR-042 returns 429 for the 61st request in a minute', function () {
        $store = Store::factory()->sellable()->create();
        Sanctum::actingAs(User::factory()->create());

        foreach (range(1, 60) as $attempt) {
            $this->getJson("/api/checkout/{$store->slug}/quote")->assertUnprocessable();
        }

        $this->getJson("/api/checkout/{$store->slug}/quote")
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });

    it('returns 401 without a token', function () {
        $this->getJson('/api/checkout/acme/quote')->assertUnauthorized();
    });
});
