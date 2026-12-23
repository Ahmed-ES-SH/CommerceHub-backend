<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Stores\Models\Store;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * A page left open for a deleted store must not change the seller's next one, so a change may name
 * the store it is meant for.
 */

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');

    $this->store = Store::factory()->rejected()->create();
    $this->store->update(['logo_object_key' => "stores/{$this->store->id}/".Str::uuid()]);
    $this->savedAttributes = $this->store->fresh()->getAttributes();
});

dataset('store changes', [
    'details' => ['patchJson', '/api/vendor/store', fn (int $storeId) => ['store_id' => $storeId, 'name' => 'Changed']],
    'logo upload, a multipart form' => ['post', '/api/vendor/store/logo', fn (int $storeId) => [
        'store_id' => (string) $storeId,
        'logo' => UploadedFile::fake()->image('logo.png', 300, 200),
    ]],
    'logo removal' => ['deleteJson', '/api/vendor/store/logo', fn (int $storeId) => ['store_id' => $storeId]],
    'resubmission' => ['postJson', '/api/vendor/store/resubmit', fn (int $storeId) => ['store_id' => $storeId]],
]);

it('refuses a change sent for another store and changes nothing', function (string $send, string $uri, Closure $payload) {
    Queue::fake();
    $otherStore = Store::factory()->create();

    $this->actingAs($this->store->owner)->{$send}($uri, $payload($otherStore->id))
        ->assertStatus(409)
        ->assertJsonPath('code', 'STORE_CHANGED');

    expect($this->store->fresh()->getAttributes())->toBe($this->savedAttributes)
        ->and($this->store->statusChanges()->count())->toBe(0)
        ->and(Storage::disk('images')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with('store changes');

it("applies a change sent for the seller's own store", function (string $send, string $uri, Closure $payload) {
    $this->actingAs($this->store->owner)->{$send}($uri, $payload($this->store->id))->assertOk();

    expect($this->store->fresh()->getAttributes())->not->toBe($this->savedAttributes);
})->with('store changes');

it('rejects a store id that is not an integer with 422', function () {
    $this->actingAs($this->store->owner)->patchJson('/api/vendor/store', ['store_id' => 'first', 'name' => 'Changed'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('store_id');

    expect($this->store->fresh()->getAttributes())->toBe($this->savedAttributes);
});

/**
 * A product of the store with one variant holding an option and stock, and one photo, returned as the variant.
 */
function catalogVariantOf(Store $store): ProductVariant
{
    $product = Product::factory()->for($store)->create();
    ProductImage::factory()->for($product)->create();

    return ProductVariant::factory()->for($product)->withStock(3)
        ->create(['attributes' => ['Color' => 'Red'], 'options_signature' => 'color:red'])
        ->setRelation('product', $product);
}

function catalogUri(string $template, ProductVariant $variant): string
{
    return strtr($template, [
        '{product}' => $variant->product_id,
        '{variant}' => $variant->id,
        '{image}' => $variant->product->images()->value('id'),
    ]);
}

/**
 * Everything a catalogue write could change.
 *
 * @return array<string, mixed>
 */
function catalogState(): array
{
    return [
        'products' => DB::table('products')->orderBy('id')->get()->all(),
        'variants' => DB::table('product_variants')->orderBy('id')->get()->all(),
        'images' => DB::table('product_images')->orderBy('id')->get()->all(),
        'movements' => DB::table('inventory_movements')->count(),
        'files' => Storage::disk('images')->allFiles(),
    ];
}

dataset('catalog changes', [
    'product creation' => ['postJson', '/api/vendor/products', fn (ProductVariant $variant, int $storeId) => [
        'store_id' => $storeId,
        'name' => 'New product',
        'category_id' => $variant->product->category_id,
        'status' => 'draft',
        'variants' => [['sku' => 'NEW-1', 'attributes' => [], 'price_cents' => 100, 'on_hand' => 1]],
    ]],
    'product details' => ['patchJson', '/api/vendor/products/{product}', fn (ProductVariant $variant, int $storeId) => ['store_id' => $storeId, 'name' => 'Changed']],
    'product deletion' => ['deleteJson', '/api/vendor/products/{product}', fn (ProductVariant $variant, int $storeId) => ['store_id' => $storeId]],
    'variant creation' => ['postJson', '/api/vendor/products/{product}/variants', fn (ProductVariant $variant, int $storeId) => [
        'store_id' => $storeId, 'sku' => 'NEW-2', 'attributes' => ['size' => 'L'], 'price_cents' => 100,
    ]],
    'variant change' => ['patchJson', '/api/vendor/products/{product}/variants/{variant}', fn (ProductVariant $variant, int $storeId) => ['store_id' => $storeId, 'price_cents' => 9900]],
    'photo upload, a multipart form' => ['post', '/api/vendor/products/{product}/images', fn (ProductVariant $variant, int $storeId) => [
        'store_id' => (string) $storeId,
        'image' => UploadedFile::fake()->image('photo.png', 600, 600),
    ]],
    'photo change' => ['patchJson', '/api/vendor/products/{product}/images/{image}', fn (ProductVariant $variant, int $storeId) => ['store_id' => $storeId, 'sort_order' => 3]],
    'photo removal' => ['deleteJson', '/api/vendor/products/{product}/images/{image}', fn (ProductVariant $variant, int $storeId) => ['store_id' => $storeId]],
    'stock change of one variant' => ['postJson', '/api/vendor/variants/{variant}/stock-adjustments', fn (ProductVariant $variant, int $storeId) => ['store_id' => $storeId, 'delta' => 1, 'note' => 'Recount']],
    'stock change of a product' => ['postJson', '/api/vendor/products/{product}/stock-adjustments', fn (ProductVariant $variant, int $storeId) => [
        'store_id' => $storeId,
        'changes' => [['variant_id' => $variant->id, 'delta' => 1, 'on_hand_seen' => 3]],
    ]],
    'option rename' => ['postJson', '/api/vendor/products/{product}/option-renames', fn (ProductVariant $variant, int $storeId) => [
        'store_id' => $storeId,
        'renames' => [['from' => 'Color', 'to' => 'Tone']],
    ]],
]);

it('refuses a catalogue change sent for another store and changes nothing', function (string $send, string $uri, Closure $payload) {
    Queue::fake();
    $otherStore = Store::factory()->create();
    $variant = catalogVariantOf($this->store);
    $before = catalogState();

    $this->actingAs($this->store->owner)->{$send}(catalogUri($uri, $variant), $payload($variant, $otherStore->id))
        ->assertStatus(409)
        ->assertJsonPath('code', 'STORE_CHANGED');

    expect(catalogState())->toEqual($before);
    Queue::assertNothingPushed();
})->with('catalog changes');

it("applies a catalogue change sent for the seller's own store", function (string $send, string $uri, Closure $payload) {
    Queue::fake();
    $variant = catalogVariantOf($this->store);
    $before = catalogState();

    $this->actingAs($this->store->owner)->{$send}(catalogUri($uri, $variant), $payload($variant, $this->store->id))
        ->assertSuccessful();

    expect(catalogState())->not->toEqual($before);
})->with('catalog changes');

// The product of a deleted store is gone too, so the old page must hear about the store, not a 404.
it('names the store change before it looks for the product or checks the other fields', function () {
    $otherStore = Store::factory()->create();

    $this->actingAs($this->store->owner)->postJson('/api/vendor/products/999999/stock-adjustments', ['store_id' => $otherStore->id])
        ->assertStatus(409)
        ->assertJsonPath('code', 'STORE_CHANGED');
});
