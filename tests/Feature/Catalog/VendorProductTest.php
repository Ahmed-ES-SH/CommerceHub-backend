<?php

use App\Domain\Catalog\Actions\DeleteProduct;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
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

/**
 * The factory's product with one variant for each set of attributes, each with its own option value.
 *
 * @param  Factory<Product>  $factory
 * @param  array<string, mixed>  ...$variants
 */
function vendorListedProduct(Factory $factory, array ...$variants): Product
{
    $product = $factory->create();

    foreach (array_values($variants) as $index => $variant) {
        ProductVariant::factory()->for($product)->create([
            'attributes' => ['Size' => "S{$index}"],
            'options_signature' => "size:s{$index}",
            ...$variant,
        ]);
    }

    return $product;
}

describe('US3 FR-CA-1 vendor products', function () {
    it('AC1 creates a product with at least one variant and a simple variant has empty options', function () {
        $store = Store::factory()->active()->create();
        $category = Category::factory()->subcategory()->create();

        $response = vendorProductRequest($store)->postJson('/api/vendor/products', vendorProductPayload($category))->assertCreated();

        expect($response->json('data.variants'))->toHaveCount(1);
        expect($response->json('data.variants.0.attributes'))->toBe([]);
        expect($response->getContent())->toContain('"attributes":{}');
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

    it('AC6 removes the photo files of a deleted product', function () {
        Queue::fake();
        $store = Store::factory()->active()->create();
        $image = ProductImage::factory()->for(Product::factory()->for($store))->create();

        vendorProductRequest($store)->deleteJson("/api/vendor/products/{$image->product_id}")->assertNoContent();

        Queue::assertPushed(
            DeleteStoredObjects::class,
            fn (DeleteStoredObjects $job): bool => $job->paths === ImageProcessor::productImagePaths($image->object_key),
        );
    });

    it('AC6 returns 409 PRODUCT_IN_ORDERS for a product with an order, even an expired one, and changes nothing', function () {
        Queue::fake();
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->active()->create();
        $variant = ProductVariant::factory()->for($product)->create();
        $image = ProductImage::factory()->for($product)->create();
        $order = Order::factory()->expired()->create(['store_id' => $store->id]);
        OrderItem::factory()->for($order)->for($variant, 'variant')->create(['store_id' => $store->id]);

        vendorProductRequest($store)->deleteJson("/api/vendor/products/{$product->id}")
            ->assertConflict()->assertJsonPath('code', 'PRODUCT_IN_ORDERS');

        $this->assertDatabaseHas('products', ['id' => $product->id, 'status' => 'active', 'archived_at' => null]);
        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'status' => 'active']);
        $this->assertModelExists($image);
        Queue::assertNothingPushed();
    });

    it('returns 409 PRODUCT_IN_ORDERS when an order is placed while the delete runs', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $variant = ProductVariant::factory()->for($product)->create();
        $order = Order::factory()->create(['store_id' => $store->id]);
        // Runs after the action has looked for orders and before it deletes.
        Product::deleting(function () use ($order, $variant, $store): void {
            OrderItem::factory()->for($order)->for($variant, 'variant')->create(['store_id' => $store->id]);
        });

        vendorProductRequest($store)->deleteJson("/api/vendor/products/{$product->id}")
            ->assertConflict()->assertJsonPath('code', 'PRODUCT_IN_ORDERS');

        $this->assertModelExists($variant);
    });

    it('does not report a product as ordered when the delete fails for another reason', function () {
        $product = Product::factory()->create();
        Product::deleting(fn () => DB::statement('SELECT * FROM a_missing_table'));

        expect(fn () => app(DeleteProduct::class)->handle($product, $product->store))->toThrow(QueryException::class);
    });

    it('AC6 archives a product without changing its variants', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->active()->create();
        $variant = ProductVariant::factory()->for($product)->withStock(4)->create();

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['status' => 'archived'])
            ->assertOk()->assertJsonPath('data.status', 'archived');

        expect($product->refresh()->archived_at)->not->toBeNull();
        $this->assertDatabaseHas('product_variants', ['id' => $variant->id, 'status' => 'active', 'on_hand' => 4]);
    });

    it('keeps the first archived_at when an archived product is archived again', function () {
        $this->travelTo('2026-01-10 12:00:00');
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->archived()->create();
        $this->travel(2)->days();

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['status' => 'archived'])
            ->assertOk()->assertJsonPath('data.archived_at', '2026-01-10T12:00:00+00:00');
    });

    it('puts an archived product with an active variant back on sale', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->archived()->create();
        ProductVariant::factory()->for($product)->create();

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.archived_at', null);
    });

    it('makes an archived product without an active variant a draft again', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->archived()->create();
        ProductVariant::factory()->for($product)->archived()->create();

        vendorProductRequest($store)->patchJson("/api/vendor/products/{$product->id}", ['status' => 'draft'])
            ->assertOk()->assertJsonPath('data.status', 'draft')->assertJsonPath('data.archived_at', null);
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

    it('treats percent and underscore in the search term as literal characters', function () {
        $store = Store::factory()->active()->create();
        $discounted = Product::factory()->for($store)->create(['name' => '50% off tote']);
        Product::factory()->for($store)->create(['name' => 'Plain tote']);

        $response = vendorProductRequest($store)->getJson('/api/vendor/products?q=%25')->assertOk();

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$discounted->id]);
    });
});

describe('US3 FR-CA-1 the vendor product list', function () {
    it('sums a product up from its active variants only', function () {
        $store = Store::factory()->active()->create();
        $product = vendorListedProduct(
            Product::factory()->for($store)->active(),
            ['sku' => 'TOTE-M', 'attributes' => ['Size' => 'M', 'Color' => 'Red'], 'price_cents' => 3000, 'compare_at_price_cents' => 3500, 'on_hand' => 9, 'reserved' => 2, 'position' => 2],
            ['sku' => 'TOTE-S', 'attributes' => [], 'options_signature' => '', 'price_cents' => 2000, 'compare_at_price_cents' => 2600, 'on_hand' => 4, 'position' => 1],
            ['sku' => 'TOTE-OLD', 'price_cents' => 100, 'on_hand' => 50, 'status' => VariantStatus::Archived],
        );
        $ids = $product->variants()->pluck('id', 'sku');

        vendorProductRequest($store)->getJson('/api/vendor/products')->assertOk()
            ->assertJsonPath('data.0.price_from_cents', 2000)
            ->assertJsonPath('data.0.price_to_cents', 3000)
            ->assertJsonPath('data.0.compare_at_from_cents', 2600)
            ->assertJsonPath('data.0.on_hand', 13)
            ->assertJsonPath('data.0.reserved', 2)
            ->assertJsonPath('data.0.available', 11)
            ->assertJsonPath('data.0.variants_count', 2)
            ->assertJsonPath('data.0.stock_rows', [
                ['variant_id' => $ids['TOTE-S'], 'variant_label' => '', 'sku' => 'TOTE-S', 'on_hand' => 4, 'reserved' => 0, 'available' => 4],
                ['variant_id' => $ids['TOTE-M'], 'variant_label' => 'Red / M', 'sku' => 'TOTE-M', 'on_hand' => 9, 'reserved' => 2, 'available' => 7],
            ])
            ->assertJsonMissingPath('data.0.variants')
            ->assertJsonMissingPath('data.0.images');
    });

    it('takes the compare-at price of the first by position among the cheapest variants', function () {
        $store = Store::factory()->active()->create();
        vendorListedProduct(
            Product::factory()->for($store),
            ['compare_at_price_cents' => 2600, 'position' => 5],
            ['compare_at_price_cents' => 2900, 'position' => 1],
        );

        vendorProductRequest($store)->getJson('/api/vendor/products')->assertOk()
            ->assertJsonPath('data.0.compare_at_from_cents', 2900);
    });

    it('sends no price, stock or photo for a product without an active variant or a photo', function () {
        $store = Store::factory()->active()->create();
        vendorListedProduct(Product::factory()->for($store), ['on_hand' => 8, 'status' => VariantStatus::Archived]);

        vendorProductRequest($store)->getJson('/api/vendor/products')->assertOk()
            ->assertJsonPath('data.0.price_from_cents', null)
            ->assertJsonPath('data.0.price_to_cents', null)
            ->assertJsonPath('data.0.compare_at_from_cents', null)
            ->assertJsonPath('data.0.on_hand', 0)
            ->assertJsonPath('data.0.reserved', 0)
            ->assertJsonPath('data.0.available', 0)
            ->assertJsonPath('data.0.variants_count', 0)
            ->assertJsonPath('data.0.stock_rows', [])
            ->assertJsonPath('data.0.image', null);
    });

    it('sends the first photo by sort order', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        ProductImage::factory()->for($product)->create(['sort_order' => 2]);
        $first = ProductImage::factory()->for($product)->create(['sort_order' => 1]);

        vendorProductRequest($store)->getJson('/api/vendor/products')->assertOk()
            ->assertJsonPath('data.0.image.id', $first->id);
    });

    it('marks an active product low on stock or sold out from what its active variants have available', function (array $variants, bool $isLow, bool $isSoldOut) {
        $store = Store::factory()->active()->create();
        vendorListedProduct(Product::factory()->for($store)->active(), ...$variants);

        vendorProductRequest($store)->getJson('/api/vendor/products')->assertOk()
            ->assertJsonPath('data.0.low_stock', $isLow)
            ->assertJsonPath('data.0.sold_out', $isSoldOut);
    })->with([
        'one unit left' => [[['on_hand' => 1]], true, false],
        'at the low stock limit' => [[['on_hand' => 5]], true, false],
        'one over the limit' => [[['on_hand' => 6]], false, false],
        'a sold out and a low variant' => [[['on_hand' => 0], ['on_hand' => 3]], true, false],
        'a sold out and a well stocked variant' => [[['on_hand' => 0], ['on_hand' => 20]], false, false],
        'every unit reserved' => [[['on_hand' => 4, 'reserved' => 4]], false, true],
        'few units left after reservations' => [[['on_hand' => 9, 'reserved' => 6]], true, false],
        'stock only on an archived variant' => [[['on_hand' => 0], ['on_hand' => 3, 'status' => VariantStatus::Archived]], false, true],
    ]);

    it('never marks a draft or archived product low on stock or sold out', function () {
        $store = Store::factory()->active()->create();
        vendorListedProduct(Product::factory()->for($store), ['on_hand' => 3]);
        vendorListedProduct(Product::factory()->for($store)->archived(), ['on_hand' => 0]);

        $response = vendorProductRequest($store)->getJson('/api/vendor/products')->assertOk();

        expect($response->json('data.*.low_stock'))->toBe([false, false])
            ->and($response->json('data.*.sold_out'))->toBe([false, false]);
    });

    it('lists the products the stock and status filters ask for', function (string $query, array $names) {
        $store = Store::factory()->active()->create();
        vendorListedProduct(Product::factory()->for($store)->active()->state(['name' => 'Low']), ['on_hand' => 3]);
        vendorListedProduct(Product::factory()->for($store)->active()->state(['name' => 'Gone']), ['on_hand' => 0]);
        vendorListedProduct(Product::factory()->for($store)->active()->state(['name' => 'Full']), ['on_hand' => 20]);
        vendorListedProduct(Product::factory()->for($store)->state(['name' => 'Draft']), ['on_hand' => 3]);

        $response = vendorProductRequest($store)->getJson("/api/vendor/products?{$query}")->assertOk();

        expect($response->json('data.*.name'))->toBe($names);
    })->with([
        'low stock' => ['stock=low', ['Low']],
        'sold out' => ['stock=sold_out', ['Gone']],
        'drafts that are low, which none can be' => ['status=draft&stock=low', []],
    ]);

    it('counts an empty parameter as not sent', function () {
        $store = Store::factory()->active()->create();
        Product::factory()->for($store)->create();
        Product::factory()->for($store)->archived()->create();

        vendorProductRequest($store)->getJson('/api/vendor/products?status=&stock=&q=&sort=&page=&per_page=')
            ->assertOk()->assertJsonCount(2, 'data');
    });

    it('returns 422 for a list parameter it cannot use', function (string $query, string $field) {
        $store = Store::factory()->active()->create();

        vendorProductRequest($store)->getJson("/api/vendor/products?{$query}")
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'unknown status' => ['status=gone', 'status'],
        'unknown stock filter' => ['stock=some', 'stock'],
        'unknown sort' => ['sort=created', 'sort'],
        'search over 255 characters' => ['q='.str_repeat('a', 256), 'q'],
        'page zero' => ['page=0', 'page'],
        'page size zero' => ['per_page=0', 'per_page'],
        'page size over 100' => ['per_page=101', 'per_page'],
    ]);

    it('finds only its own products by part of the name or of any variant SKU, ignoring case', function (string $term) {
        $store = Store::factory()->active()->create();
        $otherStore = Store::factory()->active()->create();
        foreach ([$store, $otherStore] as $seller) {
            vendorListedProduct(
                Product::factory()->for($seller)->state(['name' => 'Canvas Tote']),
                ['sku' => 'BAG-RED'],
                ['sku' => 'OLD-BLUE', 'status' => VariantStatus::Archived],
            );
        }
        vendorListedProduct(Product::factory()->for($store)->state(['name' => 'Mug']), ['sku' => 'MUG-1']);

        $response = vendorProductRequest($store)->getJson("/api/vendor/products?q={$term}")->assertOk();

        expect($response->json('data.*.name'))->toBe(['Canvas Tote'])
            ->and($response->json('meta.counts.all'))->toBe(1);
    })->with([
        'name' => ['NVAS'],
        'SKU' => ['bag-r'],
        'SKU of an archived variant' => ['old-bl'],
    ]);

    it('compares the name in its search form and the SKU as written', function (string $term, array $names) {
        $store = Store::factory()->active()->create();
        vendorListedProduct(Product::factory()->for($store)->state(['name' => 'قَهْوَة']), ['sku' => 'MUG-1']);
        vendorListedProduct(Product::factory()->for($store)->state(['name' => 'Mug']), ['sku' => 'إبريق-1']);

        $response = vendorProductRequest($store)->getJson('/api/vendor/products?q='.urlencode($term))->assertOk();

        expect($response->json('data.*.name'))->toBe($names)
            ->and($response->json('meta.counts.all'))->toBe(count($names));
    })->with([
        'a name in another spelling' => ['قهوه', ['قَهْوَة']],
        'one letter of a name' => ['ه', ['قَهْوَة']],
        'a SKU as written' => ['إبريق', ['Mug']],
        'a SKU in another spelling' => ['ابريق', []],
        'nothing left of the term' => ["\u{064B}\u{064C}", []],
    ]);

    it('orders by the sort sent, products without a price last', function (string $query, array $names) {
        $this->travelTo('2026-01-10 12:00:00');
        $store = Store::factory()->active()->create();
        vendorListedProduct(
            Product::factory()->for($store)->state(['name' => 'Banana']),
            ['price_cents' => 100, 'on_hand' => 9],
            ['price_cents' => 500, 'on_hand' => 0],
        );
        $this->travel(1)->days();
        vendorListedProduct(Product::factory()->for($store)->state(['name' => 'Damson']), ['price_cents' => 50, 'status' => VariantStatus::Archived]);
        $this->travel(1)->days();
        vendorListedProduct(Product::factory()->for($store)->active()->state(['name' => 'Apple']), ['price_cents' => 300, 'on_hand' => 10, 'reserved' => 5]);
        $this->travel(1)->days();
        vendorListedProduct(Product::factory()->for($store)->archived()->state(['name' => 'Cherry']), ['price_cents' => 200, 'on_hand' => 1]);

        $response = vendorProductRequest($store)->getJson("/api/vendor/products?{$query}")->assertOk();

        expect($response->json('data.*.name'))->toBe($names);
    })->with([
        'none, newest first' => ['', ['Cherry', 'Apple', 'Damson', 'Banana']],
        'name' => ['sort=name', ['Apple', 'Banana', 'Cherry', 'Damson']],
        'name-desc' => ['sort=name-desc', ['Damson', 'Cherry', 'Banana', 'Apple']],
        'price' => ['sort=price', ['Banana', 'Cherry', 'Apple', 'Damson']],
        'price-desc' => ['sort=price-desc', ['Apple', 'Cherry', 'Banana', 'Damson']],
        'stock' => ['sort=stock', ['Damson', 'Cherry', 'Apple', 'Banana']],
        'stock-desc' => ['sort=stock-desc', ['Banana', 'Apple', 'Cherry', 'Damson']],
        'status, ties newest first' => ['sort=status', ['Apple', 'Damson', 'Banana', 'Cherry']],
        'status-desc, ties newest first' => ['sort=status-desc', ['Cherry', 'Damson', 'Banana', 'Apple']],
    ]);

    it('lists products that tie on the sort and the creation time by id across pages', function () {
        $this->freezeTime();
        $store = Store::factory()->active()->create();
        $ids = Product::factory()->for($store)->count(3)->create()->modelKeys();

        $listed = array_map(
            fn (int $page): int => vendorProductRequest($store)->getJson("/api/vendor/products?sort=status&per_page=1&page={$page}")->json('data.0.id'),
            [1, 2, 3],
        );

        expect($listed)->toBe(array_reverse($ids));
    });

    it('counts the products that match the search, whatever else the request asks', function () {
        $store = Store::factory()->active()->create();
        $tote = Product::factory()->for($store)->state(fn () => ['name' => 'Tote '.fake()->unique()->word()]);
        vendorListedProduct($tote->active(), ['on_hand' => 3]);
        vendorListedProduct($tote->active(), ['on_hand' => 0]);
        vendorListedProduct($tote->active(), ['on_hand' => 20]);
        vendorListedProduct($tote, ['on_hand' => 3]);
        vendorListedProduct($tote->archived(), ['on_hand' => 0]);
        vendorListedProduct(Product::factory()->for($store)->active()->state(['name' => 'Mug']), ['on_hand' => 3]);

        $response = vendorProductRequest($store)->getJson('/api/vendor/products?q=tote&status=draft&stock=low&sort=name&page=2&per_page=1')->assertOk();

        expect($response->json('meta.counts'))->toEqual(['all' => 5, 'active' => 3, 'draft' => 1, 'archived' => 1, 'low_stock' => 1, 'sold_out' => 1]);
    });

    it('runs as many queries for 12 products as for 3', function () {
        $store = Store::factory()->active()->create();
        $addProducts = function (int $count) use ($store): void {
            foreach (range(1, $count) as $ignored) {
                $product = vendorListedProduct(Product::factory()->for($store)->active(), ['on_hand' => 2], ['on_hand' => 7]);
                ProductImage::factory()->for($product)->create();
            }
        };
        $countQueries = function () use ($store): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            vendorProductRequest($store)->getJson('/api/vendor/products?sort=stock')->assertOk();

            return count(DB::getQueryLog());
        };
        $addProducts(3);
        $forThree = $countQueries();

        $addProducts(9);

        expect($countQueries())->toBe($forThree);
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
