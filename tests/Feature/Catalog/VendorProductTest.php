<?php

use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use Tests\TestCase;

/** @return array<string, mixed> */
function vendorProductPayload(Category $category, array $overrides = []): array
{
    return array_merge([
        'name' => 'Canvas Tote',
        'slug' => 'canvas-tote-'.fake()->unique()->numberBetween(1000, 999999),
        'description' => 'A sturdy canvas tote.',
        'category_id' => $category->id,
        'status' => 'draft',
        'variants' => [[
            'sku' => 'TOTE-'.fake()->unique()->numberBetween(1000, 999999),
            'attributes' => [],
            'price_cents' => 2500,
            'on_hand' => 0,
        ]],
    ], $overrides);
}

function vendorProductRequest(Store $store): TestCase
{
    return test()->actingAs(User::findOrFail($store->owner_id));
}

/**
 * Variants of one product, each with its own option value so their signatures stay unique.
 *
 * @return list<array<string, mixed>>
 */
function vendorProductVariants(int $count, string $skuPrefix = 'VAR'): array
{
    $variants = [];

    for ($index = 1; $index <= $count; $index++) {
        $variants[] = [
            'sku' => $skuPrefix.'-'.$index,
            'attributes' => ['Size' => 'S'.$index],
            'options_signature' => 'size:s'.$index,
            'status' => VariantStatus::Active,
        ];
    }

    return $variants;
}

/**
 * The same variants as request payloads, without the columns the API builds itself.
 *
 * @return list<array<string, mixed>>
 */
function vendorProductVariantPayloads(int $count, string $skuPrefix = 'VAR'): array
{
    return array_map(fn (array $variant): array => [
        'sku' => $variant['sku'],
        'attributes' => $variant['attributes'],
        'price_cents' => 2500,
        'on_hand' => 0,
    ], vendorProductVariants($count, $skuPrefix));
}

/**
 * Four active variants of one product, each with its own option name, so the product carries
 * more option names than the limit allows.
 *
 * @return list<ProductVariant>
 */
function vendorProductVariantsWithFourOptionNames(Product $product): array
{
    return [
        ProductVariant::factory()->for($product)->create(['attributes' => ['Size' => 'S'], 'options_signature' => 'size:s']),
        ProductVariant::factory()->for($product)->create(['attributes' => ['Color' => 'Red'], 'options_signature' => 'color:red']),
        ProductVariant::factory()->for($product)->create(['attributes' => ['Material' => 'Cotton'], 'options_signature' => 'material:cotton']),
        ProductVariant::factory()->for($product)->create(['attributes' => ['Style' => 'Classic'], 'options_signature' => 'style:classic']),
    ];
}

describe('US3 FR-CA-1 vendor products', function () {
    it('AC1 creates a product with at least one variant and a simple variant has empty options', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        $response = vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category))->assertCreated();

        expect($response->json('data.variants'))->toHaveCount(1);
        expect($response->json('data.variants.0.attributes'))->toBe([]);
        expect($response->json('data.variants.0.options_signature'))->toBe('');
    });

    it('AC1 rejects a product with no variants', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, ['variants' => []]))
            ->assertUnprocessable()->assertJsonValidationErrors('variants');
    });

    it('AC2 rejects duplicate option combinations within one product', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();
        $payload = vendorProductPayload($category);
        $payload['variants'] = [
            ['sku' => 'TOTE-A', 'attributes' => ['Color' => 'Blue'], 'price_cents' => 2500, 'on_hand' => 0],
            ['sku' => 'TOTE-B', 'attributes' => ['Color' => 'Blue'], 'price_cents' => 3000, 'on_hand' => 0],
        ];

        vendorProductRequest($store)->postJson('/api/vendor/products', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('variants.1.attributes');

        $this->assertDatabaseCount('products', 0);
    });

    it('AC2 rejects attribute keys that differ only by case or spaces', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [['sku' => 'CASE-KEYS', 'attributes' => ['Color' => 'Blue', ' color' => 'Red'], 'price_cents' => 2500, 'on_hand' => 0]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('variants.0.attributes');
    });

    it('AC2 rejects an SKU already used by another product in this store', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        ProductVariant::factory()->for($product)->create(['sku' => 'SHARED-SKU']);
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [['sku' => 'SHARED-SKU', 'attributes' => [], 'price_cents' => 2500, 'on_hand' => 0]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('variants.0.sku');

        $this->assertDatabaseCount('products', 1);
    });

    it('AC2 allows the same SKU in another store', function () {
        $store = Store::factory()->active()->create();
        $otherStore = Store::factory()->active()->create();
        $product = Product::factory()->for($otherStore)->create();
        ProductVariant::factory()->for($product)->create(['sku' => 'SHARED-SKU']);
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [['sku' => 'SHARED-SKU', 'attributes' => [], 'price_cents' => 2500, 'on_hand' => 0]],
        ]))->assertCreated();
    });

    it('AC3 rejects compare-at price less than or equal to price', function (int $compareAtPrice): void {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [['sku' => 'PRICE-TEST', 'attributes' => [], 'price_cents' => 2500, 'compare_at_price_cents' => $compareAtPrice, 'on_hand' => 0]],
        ]))->assertUnprocessable()->assertJsonValidationErrors('variants.0.compare_at_price_cents');
    })->with([2500, 2000]);

    it('AC3 rejects variant fields outside their column limits', function (array $variantOverrides, string $errorField) {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();
        $variant = ['sku' => 'LIMIT-TEST', 'attributes' => [], 'price_cents' => 2500, 'on_hand' => 0, ...$variantOverrides];

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, ['variants' => [$variant]]))
            ->assertUnprocessable()->assertJsonValidationErrors($errorField);

        $this->assertDatabaseCount('products', 0);
    })->with([
        'negative price' => [['price_cents' => -1], 'variants.0.price_cents'],
        'non-integer price' => [['price_cents' => 25.5], 'variants.0.price_cents'],
        'price above the limit' => [['price_cents' => 100_000_000_01], 'variants.0.price_cents'],
        'stock above the limit' => [['on_hand' => 1_000_001], 'variants.0.on_hand'],
        'sku longer than its 64-character column' => [['sku' => str_repeat('S', 65)], 'variants.0.sku'],
        'attribute value with the signature delimiter' => [['attributes' => ['Color' => 'Red|Blue']], 'variants.0.attributes'],
        'attribute value longer than 50 characters' => [['attributes' => ['Color' => str_repeat('r', 51)]], 'variants.0.attributes'],
        'more than 3 attributes' => [['attributes' => array_combine(range('a', 'd'), range('a', 'd'))], 'variants.0.attributes'],
    ]);

    it('accepts variant fields exactly at their limits', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();
        $sku = str_repeat('S', 64);

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [['sku' => $sku, 'attributes' => array_combine(range('a', 'c'), array_fill(0, 3, str_repeat('v', 20))), 'price_cents' => 100_000_000_00, 'on_hand' => 1_000_000]],
        ]))->assertCreated()->assertJsonPath('data.variants.0.sku', $sku)->assertJsonPath('data.variants.0.on_hand', 1_000_000);
    });

    it('generates a valid slug when the name has no letters or digits', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();
        $payload = vendorProductPayload($category, ['name' => '★★★']);
        unset($payload['slug']);

        $slug = vendorProductRequest($store)->postJson('/api/vendor/products', $payload)->assertCreated()->json('data.slug');

        expect($slug)->toMatch('/^[a-z0-9]+(-[a-z0-9]+)*$/');
    });
    it('rejects a root category on product create and patch', function () {
        $store = Store::factory()->active()->create();
        $root = Category::factory()->create();
        $product = Product::factory()->for($store)->create();
        $payload = vendorProductPayload($root);

        vendorProductRequest($store)->postJson('/api/vendor/products', $payload)->assertUnprocessable()->assertJsonValidationErrors('category_id');
        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['category_id' => $root->id])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    });

    it('rejects an inactive level-two category on product create and patch', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create(['is_active' => false]);
        $product = Product::factory()->for($store)->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category))->assertUnprocessable()->assertJsonValidationErrors('category_id');
        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['category_id' => $category->id])->assertUnprocessable()->assertJsonValidationErrors('category_id');
    });

    it('writes each variant initial stock as one adjustment movement', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();
        $payload = vendorProductPayload($category);
        $payload['variants'] = [
            ['sku' => 'STOCK-A', 'attributes' => ['Size' => 'S'], 'price_cents' => 2500, 'on_hand' => 4],
            ['sku' => 'STOCK-B', 'attributes' => ['Size' => 'M'], 'price_cents' => 2500, 'on_hand' => 7],
        ];

        $response = vendorProductRequest($store)->postJson('/api/vendor/products', $payload)->assertCreated();
        $variantIds = collect($response->json('data.variants'))->pluck('id');

        expect(InventoryMovement::query()->whereIn('variant_id', $variantIds)->count())->toBe(2);
        foreach ($response->json('data.variants') as $variant) {
            $this->assertDatabaseHas('inventory_movements', [
                'variant_id' => $variant['id'], 'store_id' => $store->id, 'type' => 'adjustment',
                'on_hand_delta' => $variant['on_hand'], 'reserved_delta' => 0,
                'on_hand_after' => $variant['on_hand'], 'reserved_after' => 0,
            ]);
        }
    });

    it('AC6 deletes a never-ordered product with a 204 and removes its rows', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $variant = ProductVariant::factory()->for($product)->create();

        vendorProductRequest($store)->deleteJson("/api/vendor/products/{$product->id}")->assertNoContent();

        $this->assertDatabaseMissing('products', ['id' => $product->id]);
        $this->assertDatabaseMissing('product_variants', ['id' => $variant->id]);
    });

    it('AC6 archives instead of deleting a product referenced by an order item', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $variant = ProductVariant::factory()->for($product)->create();
        $order = Order::factory()->create(['store_id' => $store->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'store_id' => $store->id, 'variant_id' => $variant->id]);

        $response = vendorProductRequest($store)->deleteJson("/api/vendor/products/{$product->id}")->assertOk()
            ->assertJsonPath('data.status', 'archived')->assertJsonStructure(['data' => ['archived_at']]);
        expect($response->json('data.archived_at'))->not->toBeNull();

        $this->assertDatabaseHas('products', ['id' => $product->id, 'status' => 'archived']);
        expect(Product::query()->findOrFail($product->id)->archived_at)->not->toBeNull();
    });

    it('rejects archiving the last active variant of an active product', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->active()->create();
        $variant = ProductVariant::factory()->for($product)->create();

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", ['status' => 'archived'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'status' => 'active']);
    });

    it('ignores stock fields sent to variant patch and keeps stock unchanged', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $variant = ProductVariant::factory()->for($product)->withStock(8)->create(['reserved' => 3]);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", [
            'on_hand' => 1, 'reserved' => 0, 'price_cents' => 3000,
        ])->assertOk();

        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'on_hand' => 8, 'reserved' => 3]);
    });

    it('lists only this store products and applies the status filter', function () {
        $store = Store::factory()->active()->create();
        $otherStore = Store::factory()->active()->create();
        $draft = Product::factory()->for($store)->create();
        Product::factory()->for($store)->active()->create();
        Product::factory()->for($otherStore)->create();

        $response = vendorProductRequest($store)->getJson('/api/vendor/products?status=draft')->assertOk();

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$draft->id]);
    });

    it('returns 404 for another store product on show update and delete', function () {
        $store = Store::factory()->active()->create();
        $otherStore = Store::factory()->active()->create();
        $product = Product::factory()->for($otherStore)->create();

        vendorProductRequest($store)->getJson("/api/vendor/products/{$product->id}")->assertNotFound();
        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['name' => 'Changed'])->assertNotFound();
        vendorProductRequest($store)->deleteJson("/api/vendor/products/{$product->id}")->assertNotFound();
    });
    it('shows and updates a product belonging to the vendor store', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        vendorProductRequest($store)->getJson("/api/vendor/products/{$product->id}")->assertOk();
        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['name' => 'Updated tote'])
            ->assertOk()->assertJsonPath('data.name', 'Updated tote');
    });

    it('adds a variant to a product', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        vendorProductRequest($store)->postJson("/api/vendor/products/{$product->id}/variants", [
            'sku' => 'NEW-VARIANT', 'attributes' => ['Size' => 'Large'], 'price_cents' => 3500, 'on_hand' => 2,
        ])->assertCreated();
    });

    it('US3 FR-CA-1 rejects activating a product with no active variant', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        ProductVariant::factory()->for($product)->create([
            'status' => VariantStatus::Archived,
        ]);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['status' => 'active'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'status' => 'draft']);
    });

    it('keeps the original archived_at when an archived ordered product is deleted again', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $variant = ProductVariant::factory()->for($product)->create();
        $order = Order::factory()->create(['store_id' => $store->id]);
        OrderItem::factory()->create(['order_id' => $order->id, 'store_id' => $store->id, 'variant_id' => $variant->id]);

        $firstArchivedAt = vendorProductRequest($store)->deleteJson("/api/vendor/products/{$product->id}")->assertOk()->json('data.archived_at');
        $this->travel(2)->days();

        vendorProductRequest($store)->deleteJson("/api/vendor/products/{$product->id}")->assertOk()
            ->assertJsonPath('data.archived_at', $firstArchivedAt);
    });

    it('treats percent and underscore in the search term as literal characters', function () {
        $store = Store::factory()->active()->create();
        $discounted = Product::factory()->for($store)->create(['name' => '50% off tote']);
        Product::factory()->for($store)->create(['name' => 'Plain tote']);

        $response = vendorProductRequest($store)->getJson('/api/vendor/products?q=%25')->assertOk();

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$discounted->id]);
    });
});

describe('US3 FR-012 product limits', function () {
    it('AC1 accepts three option names spread over different variants', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [
                ['sku' => 'NAME-1', 'attributes' => ['Size' => 'S'], 'price_cents' => 2500, 'on_hand' => 0],
                ['sku' => 'NAME-2', 'attributes' => ['Color' => 'Red'], 'price_cents' => 2500, 'on_hand' => 0],
                ['sku' => 'NAME-3', 'attributes' => ['Material' => 'Cotton'], 'price_cents' => 2500, 'on_hand' => 0],
            ],
        ]))->assertCreated()->assertJsonCount(3, 'data.variants');
    });

    it('AC1 rejects a fourth option name on another variant', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [
                ['sku' => 'NAME-1', 'attributes' => ['Size' => 'S'], 'price_cents' => 2500, 'on_hand' => 0],
                ['sku' => 'NAME-2', 'attributes' => ['Color' => 'Red'], 'price_cents' => 2500, 'on_hand' => 0],
                ['sku' => 'NAME-3', 'attributes' => ['Material' => 'Cotton'], 'price_cents' => 2500, 'on_hand' => 0],
                ['sku' => 'NAME-4', 'attributes' => ['Style' => 'Classic'], 'price_cents' => 2500, 'on_hand' => 0],
            ],
        ]))->assertUnprocessable()->assertJsonValidationErrors('variants');

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
    });

    it('AC1 counts option names that differ only in case or spaces as one', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => [
                ['sku' => 'CASE-1', 'attributes' => ['Size' => 'S'], 'price_cents' => 2500, 'on_hand' => 0],
                ['sku' => 'CASE-2', 'attributes' => [' size' => 'M'], 'price_cents' => 2500, 'on_hand' => 0],
                ['sku' => 'CASE-3', 'attributes' => ['SIZE' => 'L'], 'price_cents' => 2500, 'on_hand' => 0],
            ],
        ]))->assertCreated()->assertJsonCount(3, 'data.variants');
    });

    it('AC2 accepts a product with fifty variants', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => vendorProductVariantPayloads(50),
        ]))->assertCreated()->assertJsonCount(50, 'data.variants');
    });

    it('AC2 rejects fifty-one variants and stores nothing', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, [
            'variants' => vendorProductVariantPayloads(51),
        ]))->assertUnprocessable()->assertJsonValidationErrors('variants');

        $this->assertDatabaseCount('products', 0);
        $this->assertDatabaseCount('product_variants', 0);
    });

    it('AC3 rejects a fourth option name when adding a variant', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        ProductVariant::factory()->for($product)->create(['attributes' => ['Size' => 'S'], 'options_signature' => 'size:s']);
        ProductVariant::factory()->for($product)->create(['attributes' => ['Color' => 'Red'], 'options_signature' => 'color:red']);
        ProductVariant::factory()->for($product)->create(['attributes' => ['Material' => 'Cotton'], 'options_signature' => 'material:cotton']);

        vendorProductRequest($store)->postJson("/api/vendor/products/{$product->id}/variants", [
            'sku' => 'NAME-4', 'attributes' => ['Style' => 'Classic'], 'price_cents' => 2500, 'on_hand' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('attributes');

        $this->assertDatabaseMissing('product_variants', ['sku' => 'NAME-4']);
    });

    it('AC3 rejects the fifty-first active variant', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        foreach (vendorProductVariants(50) as $variant) {
            ProductVariant::factory()->for($product)->create($variant);
        }

        vendorProductRequest($store)->postJson("/api/vendor/products/{$product->id}/variants", [
            'sku' => 'VAR-51', 'attributes' => ['Size' => 'S51'], 'price_cents' => 2500, 'on_hand' => 0,
        ])->assertUnprocessable()->assertJsonValidationErrors('variants');

        $this->assertDatabaseCount('product_variants', 50);
    });

    it('AC3 accepts a variant when one of the fifty variants is archived', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        foreach (vendorProductVariants(49) as $variant) {
            ProductVariant::factory()->for($product)->create($variant);
        }
        ProductVariant::factory()->for($product)->archived()->create([
            'sku' => 'VAR-ARCHIVED', 'attributes' => ['Size' => 'S-archived'], 'options_signature' => 'size:s-archived',
        ]);

        vendorProductRequest($store)->postJson("/api/vendor/products/{$product->id}/variants", [
            'sku' => 'VAR-50', 'attributes' => ['Size' => 'S50'], 'price_cents' => 2500, 'on_hand' => 0,
        ])->assertCreated();

        $this->assertDatabaseCount('product_variants', 51);
        expect(ProductVariant::query()->where('product_id', $product->id)->where('status', VariantStatus::Active)->count())->toBe(50);
    });

    it('AC4 rejects a fourth option name when updating a variant', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $variant = ProductVariant::factory()->for($product)->create(['attributes' => ['Size' => 'S'], 'options_signature' => 'size:s']);
        ProductVariant::factory()->for($product)->create(['attributes' => ['Color' => 'Red'], 'options_signature' => 'color:red']);
        ProductVariant::factory()->for($product)->create(['attributes' => ['Material' => 'Cotton'], 'options_signature' => 'material:cotton']);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", [
            'attributes' => ['Size' => 'S', 'Style' => 'Classic'],
        ])->assertUnprocessable()->assertJsonValidationErrors('attributes');

        expect($variant->refresh()->attributes)->toBe(['Size' => 'S'])
            ->and($variant->options_signature)->toBe('size:s');
    });

    it('AC4 allows renaming the only option name of the only variant', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $variant = ProductVariant::factory()->for($product)->create(['attributes' => ['Size' => 'S'], 'options_signature' => 'size:s']);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", [
            'attributes' => ['Color' => 'Red'],
        ])->assertOk();

        expect($variant->refresh()->attributes)->toBe(['Color' => 'Red'])
            ->and($variant->options_signature)->toBe('color:red');
    });

    it('AC4 rejects reactivating the fifty-first variant', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        foreach (vendorProductVariants(50) as $variant) {
            ProductVariant::factory()->for($product)->create($variant);
        }
        $archived = ProductVariant::factory()->for($product)->archived()->create([
            'sku' => 'VAR-ARCHIVED', 'attributes' => ['Size' => 'S-archived'], 'options_signature' => 'size:s-archived',
        ]);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$archived->id}", ['status' => 'active'])
            ->assertUnprocessable()->assertJsonValidationErrors('status');

        expect($archived->refresh()->status)->toBe(VariantStatus::Archived);
    });

    it('AC4 rejects reactivating a variant that carries a fourth option name', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        ProductVariant::factory()->for($product)->create(['attributes' => ['Size' => 'S'], 'options_signature' => 'size:s']);
        ProductVariant::factory()->for($product)->create(['attributes' => ['Color' => 'Red'], 'options_signature' => 'color:red']);
        ProductVariant::factory()->for($product)->create(['attributes' => ['Material' => 'Cotton'], 'options_signature' => 'material:cotton']);
        $archived = ProductVariant::factory()->for($product)->archived()->create([
            'attributes' => ['Style' => 'Classic'], 'options_signature' => 'style:classic',
        ]);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$archived->id}", ['status' => 'active'])
            ->assertUnprocessable()->assertJsonValidationErrors('attributes');

        expect($archived->refresh()->status)->toBe(VariantStatus::Archived);
    });

    it('AC4 allows a price change on a product with fifty active variants', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        $variants = [];
        foreach (vendorProductVariants(50) as $variant) {
            $variants[] = ProductVariant::factory()->for($product)->create($variant);
        }

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variants[0]->id}", ['price_cents' => 3000])
            ->assertOk()->assertJsonPath('data.price_cents', 3000);

        expect($variants[0]->refresh()->price_cents)->toBe(3000);
    });

    it('AC4 allows archiving a variant of a product with fifty active variants', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        $variants = [];
        foreach (vendorProductVariants(50) as $variant) {
            $variants[] = ProductVariant::factory()->for($product)->create($variant);
        }

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variants[0]->id}", ['status' => 'archived'])
            ->assertOk();

        expect($variants[0]->refresh()->status)->toBe(VariantStatus::Archived);
    });

    it('AC4 allows a price change on a product that already has four option names', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        [$variant] = vendorProductVariantsWithFourOptionNames($product);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", ['price_cents' => 3000])
            ->assertOk()->assertJsonPath('data.price_cents', 3000);

        expect($variant->refresh()->price_cents)->toBe(3000);
    });

    it('AC4 allows an active variant to stay active with a new price', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        [$variant] = vendorProductVariantsWithFourOptionNames($product);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", [
            'status' => 'active', 'price_cents' => 3000,
        ])->assertOk()->assertJsonPath('data.price_cents', 3000)->assertJsonPath('data.status', 'active');

        expect($variant->refresh()->price_cents)->toBe(3000)
            ->and($variant->status)->toBe(VariantStatus::Active);
    });

    it('AC4 allows changing only the value of an existing option name', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        [$variant] = vendorProductVariantsWithFourOptionNames($product);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", [
            'attributes' => ['Size' => 'M'],
        ])->assertOk();

        expect($variant->refresh()->attributes)->toBe(['Size' => 'M'])
            ->and($variant->options_signature)->toBe('size:m');
    });

    it('AC4 rejects a new option name on a product that already has four option names', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        [$variant] = vendorProductVariantsWithFourOptionNames($product);

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variant->id}", [
            'attributes' => ['Size' => 'S', 'Fit' => 'Regular'],
        ])->assertUnprocessable()->assertJsonValidationErrors('attributes');

        expect($variant->refresh()->attributes)->toBe(['Size' => 'S']);
    });

    it('AC4 allows a price change on a product with fifty-one active variants', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();

        $variants = [];
        foreach (vendorProductVariants(51) as $variant) {
            $variants[] = ProductVariant::factory()->for($product)->create($variant);
        }

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}/variants/{$variants[0]->id}", ['price_cents' => 3000])
            ->assertOk()->assertJsonPath('data.price_cents', 3000);

        expect($variants[0]->refresh()->price_cents)->toBe(3000);
    });

    it('AC5 creates an active product without an image', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        $response = vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category, ['status' => 'active']))
            ->assertCreated()
            ->assertJsonPath('data.status', 'active');

        expect($response->json('data.images'))->toBe([]);
    });
});
