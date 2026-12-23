<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\Queue;

/*
 * One stock change for several variants of a product, all of them or none
 * (`POST /api/vendor/products/{id}/stock-adjustments`, US-CAT-03 AC1).
 */

beforeEach(function () {
    Queue::fake();

    $this->store = Store::factory()->active()->create();
    $this->product = Product::factory()->active()->for($this->store)->create();
    $this->red = ProductVariant::factory()->for($this->product)->create([
        'sku' => 'SHIRT-RED', 'attributes' => ['color' => 'Red'], 'options_signature' => 'color:red', 'on_hand' => 10, 'reserved' => 2,
    ]);
    $this->blue = ProductVariant::factory()->for($this->product)->archived()->create([
        'sku' => 'SHIRT-BLUE', 'attributes' => ['color' => 'Blue'], 'options_signature' => 'color:blue', 'on_hand' => 4, 'reserved' => 1,
    ]);
    $this->url = "/api/vendor/products/{$this->product->id}/stock-adjustments";
});

it('changes every listed variant, archived ones too, with one movement each and answers them by id', function () {
    $body = [
        'changes' => [
            ['variant_id' => $this->blue->id, 'delta' => 6, 'on_hand_seen' => 4],
            ['variant_id' => $this->red->id, 'delta' => -3, 'on_hand_seen' => 10],
        ],
        'note' => 'Monthly count',
    ];

    $response = $this->actingAs($this->store->owner)->postJson($this->url, $body);

    $response->assertOk()->assertJsonPath('data', [
        ['variant_id' => $this->red->id, 'variant_label' => 'Red', 'sku' => 'SHIRT-RED', 'on_hand' => 7, 'reserved' => 2, 'available' => 5],
        ['variant_id' => $this->blue->id, 'variant_label' => 'Blue', 'sku' => 'SHIRT-BLUE', 'on_hand' => 10, 'reserved' => 1, 'available' => 9],
    ]);
    $movement = ['type' => 'adjustment', 'note' => 'Monthly count', 'actor_type' => 'vendor', 'actor_id' => $this->store->owner_id];
    expect(InventoryMovement::query()->orderBy('variant_id')->get(['variant_id', 'on_hand_delta', 'on_hand_after', 'type', 'note', 'actor_type', 'actor_id'])->toArray())
        ->toEqual([
            ['variant_id' => $this->red->id, 'on_hand_delta' => -3, 'on_hand_after' => 7, ...$movement],
            ['variant_id' => $this->blue->id, 'on_hand_delta' => 6, 'on_hand_after' => 10, ...$movement],
        ])
        ->and($this->red->fresh()->on_hand)->toBe(7)
        ->and($this->blue->fresh()->on_hand)->toBe(10);
    Queue::assertPushed(RevalidateStorefront::class, 1);
});

it('records no note when none is sent', function (array $note) {
    $body = ['changes' => [['variant_id' => $this->red->id, 'delta' => 1, 'on_hand_seen' => 10]], ...$note];

    $this->actingAs($this->store->owner)->postJson($this->url, $body)->assertOk();

    expect(InventoryMovement::query()->sole()->note)->toBeNull();
})->with([
    'left out' => [[]],
    'left empty' => [['note' => '']],
]);

// The refused row has the higher id, so the row before it has already been handled when it fails.
it("changes nothing and answers 409 with every requested variant's numbers", function (int $delta, int $onHandSeen) {
    $body = ['changes' => [
        ['variant_id' => $this->blue->id, 'delta' => $delta, 'on_hand_seen' => $onHandSeen],
        ['variant_id' => $this->red->id, 'delta' => 5, 'on_hand_seen' => 10],
    ]];

    $response = $this->actingAs($this->store->owner)->postJson($this->url, $body);

    $response->assertStatus(409)
        ->assertJsonPath('code', 'STOCK_CHANGED')
        ->assertJsonPath('errors', null)
        ->assertJsonPath('details.variants', [
            ['variant_id' => $this->red->id, 'on_hand' => 10, 'reserved' => 2, 'available' => 8],
            ['variant_id' => $this->blue->id, 'on_hand' => 4, 'reserved' => 1, 'available' => 3],
        ]);
    expect($this->red->fresh()->on_hand)->toBe(10)
        ->and($this->blue->fresh()->on_hand)->toBe(4)
        ->and(InventoryMovement::query()->count())->toBe(0);
    Queue::assertNothingPushed();
})->with([
    'on_hand is no longer what the seller saw' => [1, 3],
    'the stock would fall below what is reserved' => [-4, 4],
]);

it('does not count a retried change twice', function () {
    $body = ['changes' => [['variant_id' => $this->red->id, 'delta' => 5, 'on_hand_seen' => 10]]];
    $this->actingAs($this->store->owner)->postJson($this->url, $body)->assertOk();

    $response = $this->postJson($this->url, $body);

    $response->assertStatus(409)->assertJsonPath('code', 'STOCK_CHANGED');
    expect($this->red->fresh()->on_hand)->toBe(15)
        ->and(InventoryMovement::query()->count())->toBe(1);
});

it('rejects an invalid request with 422 and writes nothing', function (Closure $body, string $errorField) {
    $response = $this->actingAs($this->store->owner)->postJson($this->url, $body($this->red->id));

    $response->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors($errorField);
    expect($this->red->fresh()->on_hand)->toBe(10)
        ->and(InventoryMovement::query()->count())->toBe(0);
})->with([
    'no rows' => [fn () => ['changes' => []], 'changes'],
    'rows that are not a list' => [fn (int $id) => ['changes' => ['first' => ['variant_id' => $id, 'delta' => 1, 'on_hand_seen' => 10]]], 'changes'],
    'more than 50 rows' => [fn () => ['changes' => array_map(fn (int $id) => ['variant_id' => $id, 'delta' => 1, 'on_hand_seen' => 0], range(1, 51))], 'changes'],
    'no variant id' => [fn () => ['changes' => [['delta' => 1, 'on_hand_seen' => 10]]], 'changes.0.variant_id'],
    'a variant named twice' => [fn (int $id) => ['changes' => [
        ['variant_id' => $id, 'delta' => 1, 'on_hand_seen' => 10],
        ['variant_id' => (string) $id, 'delta' => 1, 'on_hand_seen' => 10],
    ]], 'changes.1.variant_id'],
    'zero delta' => [fn (int $id) => ['changes' => [['variant_id' => $id, 'delta' => 0, 'on_hand_seen' => 10]]], 'changes.0.delta'],
    'delta above the stock limit' => [fn (int $id) => ['changes' => [['variant_id' => $id, 'delta' => 1_000_001, 'on_hand_seen' => 10]]], 'changes.0.delta'],
    'no on_hand_seen' => [fn (int $id) => ['changes' => [['variant_id' => $id, 'delta' => 1]]], 'changes.0.on_hand_seen'],
    'negative on_hand_seen' => [fn (int $id) => ['changes' => [['variant_id' => $id, 'delta' => 1, 'on_hand_seen' => -1]]], 'changes.0.on_hand_seen'],
    'note longer than its 255-character column' => [fn (int $id) => [
        'changes' => [['variant_id' => $id, 'delta' => 1, 'on_hand_seen' => 10]],
        'note' => str_repeat('a', 256),
    ], 'note'],
]);

it("answers 404 and writes nothing for what isn't this product's", function (Closure $target) {
    $otherProductsVariant = ProductVariant::factory()->for(Product::factory()->for($this->store))->create(['on_hand' => 10]);
    $otherStoresVariant = ProductVariant::factory()->create(['on_hand' => 10]);
    [$productId, $variants] = $target($this->red, $otherProductsVariant, $otherStoresVariant);
    $changes = array_map(fn (ProductVariant $variant) => ['variant_id' => $variant->id, 'delta' => 1, 'on_hand_seen' => $variant->on_hand], $variants);

    $response = $this->actingAs($this->store->owner)->postJson("/api/vendor/products/{$productId}/stock-adjustments", ['changes' => $changes]);

    $response->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    expect(ProductVariant::query()->whereKey([$this->red->id, $otherProductsVariant->id, $otherStoresVariant->id])->pluck('on_hand')->all())->toBe([10, 10, 10])
        ->and(InventoryMovement::query()->count())->toBe(0);
})->with([
    "another product's variant beside one of this product's" => [fn (ProductVariant $own, ProductVariant $otherProducts) => [$own->product_id, [$own, $otherProducts]]],
    "another store's product" => [fn (ProductVariant $own, ProductVariant $otherProducts, ProductVariant $otherStores) => [$otherStores->product_id, [$otherStores]]],
]);
