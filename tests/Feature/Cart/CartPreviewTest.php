<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Stores\Models\Store;

/*
 * `POST /api/cart/preview` (FR-020, US-CART-01): a guest cart holds only ids and quantities; the
 * platform answers with live names, prices and availability.
 */

describe('US1 FR-020 US-CART-01 cart preview', function () {
    it('AC1 groups the lines by store with a subtotal each and counts every item', function () {
        $acme = Store::factory()->sellable()->create(['name' => 'Acme', 'theme' => ['primary' => '#112233']]);
        $hoodie = ProductVariant::factory()
            ->for(Product::factory()->for($acme)->active()->state(['name' => 'Hoodie', 'slug' => 'hoodie']))
            ->withStock(10)->withReserved(2)
            ->create(['price_cents' => 2500, 'compare_at_price_cents' => 3000, 'attributes' => ['size' => 'M', 'color' => 'Red'], 'options_signature' => 'color:red|size:m']);
        $mug = ProductVariant::factory()->for(Product::factory()->for($acme)->active()->state(['name' => 'Mug', 'slug' => 'mug']))->withStock(5)->create(['price_cents' => 900]);
        $lamp = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(5)->create(['price_cents' => 4000]);

        $this->postJson('/api/cart/preview', ['items' => [
            ['variant_id' => $hoodie->id, 'quantity' => 2],
            ['variant_id' => $lamp->id, 'quantity' => 1],
            ['variant_id' => $mug->id, 'quantity' => 3],
        ]])
            ->assertOk()
            ->assertJsonCount(2, 'data.stores')
            ->assertJsonPath('data.stores.0.store', ['id' => $acme->id, 'slug' => $acme->slug, 'name' => 'Acme', 'can_sell' => true, 'theme' => ['primary' => '#112233']])
            ->assertJsonPath('data.stores.0.items.0', [
                'variant_id' => $hoodie->id,
                'product_name' => 'Hoodie',
                'product_slug' => 'hoodie',
                'variant_label' => 'Red / M',
                'quantity' => 2,
                'unit_price_cents' => 2500,
                'compare_at_price_cents' => 3000,
                'available' => 8,
                'image' => null,
            ])
            ->assertJsonPath('data.stores.0.items.1', [
                'variant_id' => $mug->id,
                'product_name' => 'Mug',
                'product_slug' => 'mug',
                'variant_label' => '',
                'quantity' => 3,
                'unit_price_cents' => 900,
                'compare_at_price_cents' => null,
                'available' => 5,
                'image' => null,
            ])
            ->assertJsonPath('data.stores.0.subtotal_cents', 7700)
            ->assertJsonPath('data.stores.1.store.id', $lamp->store_id)
            ->assertJsonPath('data.stores.1.subtotal_cents', 4000)
            ->assertJsonPath('data.adjustments', [])
            ->assertJsonPath('data.item_count', 6);
    });

    it('leaves the units that cannot be bought now out of the subtotal, but still counts them', function (int $stock, int $subtotalCents) {
        $store = Store::factory()->sellable()->create();
        $scarce = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock($stock)->create(['price_cents' => 1000]);
        $inStock = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(5)->create(['price_cents' => 900]);

        $this->postJson('/api/cart/preview', ['items' => [
            ['variant_id' => $scarce->id, 'quantity' => 5],
            ['variant_id' => $inStock->id, 'quantity' => 1],
        ]])
            ->assertOk()
            ->assertJsonPath('data.stores.0.subtotal_cents', $subtotalCents)
            ->assertJsonPath('data.stores.0.items.0.quantity', 5)
            ->assertJsonPath('data.item_count', 6);
    })->with([
        'sold-out line' => [0, 900],
        'line of 5 with 3 available' => [3, 3900],
    ]);

    it('returns the URLs of the first product image', function () {
        $product = Product::factory()->for(Store::factory()->sellable())->active()->create();
        $variant = ProductVariant::factory()->for($product)->withStock(1)->create();
        ProductImage::factory()->for($product)->create(['store_id' => $product->store_id, 'sort_order' => 2]);
        $first = ProductImage::factory()->for($product)->create(['store_id' => $product->store_id, 'sort_order' => 1]);

        $response = $this->postJson('/api/cart/preview', ['items' => [['variant_id' => $variant->id, 'quantity' => 1]]])->assertOk();

        expect($response->json('data.stores.0.items.0.image.urls.400'))->toEndWith("{$first->object_key}_400.webp");
    });

    it('reports a variant that cannot be bought only as removed_unavailable, naming active products only', function (Closure $makeVariantId, ?string $productName) {
        $variantId = $makeVariantId();

        $this->postJson('/api/cart/preview', ['items' => [['variant_id' => $variantId, 'quantity' => 2]]])
            ->assertOk()
            ->assertJsonPath('data.stores', [])
            ->assertJsonPath('data.adjustments', [['variant_id' => $variantId, 'product_name' => $productName, 'type' => 'removed_unavailable', 'from' => 2, 'to' => 0]])
            ->assertJsonPath('data.item_count', 0);
    })->with([
        'unknown variant' => [fn (): int => 999999999, null],
        'archived variant' => [fn (): int => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->active()->state(['name' => 'Hoodie']))->archived()->create()->id, 'Hoodie'],
        'draft product' => [fn (): int => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable()))->create()->id, null],
        'archived product' => [fn (): int => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->archived())->create()->id, null],
    ]);

    it('keeps the group of a suspended store with can_sell false', function () {
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->suspended())->active())->withStock(5)->create();

        $this->postJson('/api/cart/preview', ['items' => [['variant_id' => $variant->id, 'quantity' => 1]]])
            ->assertOk()
            ->assertJsonPath('data.stores.0.store.can_sell', false)
            ->assertJsonPath('data.stores.0.items.0.variant_id', $variant->id);
    });

    it('never reads a price from the request', function () {
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(5)->create(['price_cents' => 2500]);

        $this->postJson('/api/cart/preview', ['items' => [
            ['variant_id' => $variant->id, 'quantity' => 1, 'unit_price_cents' => 1, 'price_cents' => 1],
        ]])
            ->assertOk()
            ->assertJsonPath('data.stores.0.items.0.unit_price_cents', 2500)
            ->assertJsonPath('data.stores.0.subtotal_cents', 2500);
    });

    it('returns 422 for invalid lines', function (array $payload, string $field) {
        $this->postJson('/api/cart/preview', $payload)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'no items key' => [[], 'items'],
        'more than 50 lines' => [['items' => array_map(fn (int $id): array => ['variant_id' => $id, 'quantity' => 1], range(1, 51))], 'items'],
        'quantity 0' => [['items' => [['variant_id' => 1, 'quantity' => 0]]], 'items.0.quantity'],
        'quantity 11' => [['items' => [['variant_id' => 1, 'quantity' => 11]]], 'items.0.quantity'],
        'non-numeric variant' => [['items' => [['variant_id' => 'abc', 'quantity' => 1]]], 'items.0.variant_id'],
        'the same variant twice' => [['items' => [['variant_id' => 1, 'quantity' => 1], ['variant_id' => 1, 'quantity' => 1]]], 'items.0.variant_id'],
    ]);

    it('FR-042 returns 429 after 60 previews in a minute from one IP', function () {
        foreach (range(1, 60) as $attempt) {
            $this->postJson('/api/cart/preview', ['items' => []])->assertOk();
        }

        $this->postJson('/api/cart/preview', ['items' => []])
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });
});
