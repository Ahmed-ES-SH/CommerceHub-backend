<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;

/**
 * Records a stock movement for a store's variant with an explicit creation time, so the newest-first
 * order of the movements list does not depend on the database clock.
 *
 * @param  array<string, mixed>  $attributes
 */
function createStockMovement(Store $store, ProductVariant $variant, array $attributes, ?Carbon $createdAt = null): InventoryMovement
{
    $movement = InventoryMovement::factory()->create([
        'store_id' => $store->id,
        'variant_id' => $variant->id,
        ...$attributes,
    ]);

    if ($createdAt !== null) {
        $movement->forceFill(['created_at' => $createdAt])->save();
    }

    return $movement;
}

/**
 * A variant of the given store with its own product, optionally carrying stock and reservations.
 */
function variantOfStore(Store $store, int $onHand = 0, int $reserved = 0): ProductVariant
{
    return ProductVariant::factory()
        ->for(Product::factory()->state(['store_id' => $store->id]))
        ->create(['on_hand' => $onHand, 'reserved' => $reserved]);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('US3 AC5 FR-IN-1 stock adjustments', function () {
    it('records one adjustment movement with the note and the vendor as actor and returns the updated variant', function () {
        $store = Store::factory()->active()->create();
        $variant = variantOfStore($store, onHand: 5);
        $vendor = User::findOrFail($store->owner_id);

        $response = $this->actingAs($vendor)
            ->postJson("/api/vendor/variants/{$variant->id}/stock-adjustments", [
                'delta' => -2,
                'note' => 'Damaged in storage',
            ])
            ->assertOk()
            ->assertJsonPath('data.id', $variant->id)
            ->assertJsonPath('data.on_hand', 3)
            ->assertJsonPath('data.reserved', 0)
            ->assertJsonPath('data.available', 3)
            ->assertJsonStructure(['data' => ['id', 'on_hand', 'reserved', 'available']]);

        expect($variant->fresh())
            ->on_hand->toBe(3)
            ->reserved->toBe(0);

        expect(InventoryMovement::query()->sole())
            ->type->value->toBe('adjustment')
            ->variant_id->toBe($variant->id)
            ->order_id->toBeNull()
            ->on_hand_delta->toBe(-2)
            ->reserved_delta->toBe(0)
            ->on_hand_after->toBe(3)
            ->reserved_after->toBe(0)
            ->note->toBe('Damaged in storage')
            ->actor_type->value->toBe('vendor')
            ->actor_id->toBe($vendor->id);
    });

    it('rejects an invalid adjustment without writing anything', function (array $payload, string $errorField) {
        $store = Store::factory()->active()->create();
        $variant = variantOfStore($store, onHand: 5, reserved: 3);

        $this->actingAs(User::findOrFail($store->owner_id))
            ->postJson("/api/vendor/variants/{$variant->id}/stock-adjustments", $payload)
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($errorField);

        expect($variant->fresh())
            ->on_hand->toBe(5)
            ->reserved->toBe(3)
            ->and(InventoryMovement::query()->count())->toBe(0);
    })->with([
        'zero delta' => [['delta' => 0, 'note' => 'No change'], 'delta'],
        'missing note' => [['delta' => 1], 'note'],
        'note longer than its 255-character column' => [['delta' => 1, 'note' => str_repeat('a', 256)], 'note'],
        'delta above the stock limit' => [['delta' => 1_000_001, 'note' => 'Bulk'], 'delta'],
        'on_hand one below reserved' => [['delta' => -3, 'note' => 'Recount'], 'delta'],
        'on_hand below zero' => [['delta' => -6, 'note' => 'Recount'], 'delta'],
    ]);

    it('accepts a delta that leaves on_hand exactly at the reserved stock', function () {
        $store = Store::factory()->active()->create();
        $variant = variantOfStore($store, onHand: 5, reserved: 3);

        $this->actingAs(User::findOrFail($store->owner_id))
            ->postJson("/api/vendor/variants/{$variant->id}/stock-adjustments", ['delta' => -2, 'note' => 'Recount'])
            ->assertOk()
            ->assertJsonPath('data.on_hand', 3)
            ->assertJsonPath('data.available', 0);
    });
    it('answers 404 for another store variant and changes nothing', function () {
        $store = Store::factory()->active()->create();
        $otherStore = Store::factory()->active()->create();
        $otherVariant = variantOfStore($otherStore, onHand: 5);

        $this->actingAs(User::findOrFail($store->owner_id))
            ->postJson("/api/vendor/variants/{$otherVariant->id}/stock-adjustments", [
                'delta' => -1,
                'note' => 'Wrong store',
            ])
            ->assertStatus(404)
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($otherVariant->fresh()->on_hand)->toBe(5)
            ->and(InventoryMovement::query()->count())->toBe(0);
    });

    it('lists only this store movements newest first', function () {
        $store = Store::factory()->active()->create();
        $firstVariant = variantOfStore($store, onHand: 6);
        $secondVariant = variantOfStore($store, onHand: 7);
        $otherStore = Store::factory()->active()->create();
        $otherVariant = variantOfStore($otherStore, onHand: 9);

        createStockMovement($store, $firstVariant, [
            'on_hand_delta' => 1,
            'on_hand_after' => 6,
            'note' => 'First count',
        ], now()->subHours(2));
        createStockMovement($store, $secondVariant, [
            'on_hand_delta' => 2,
            'on_hand_after' => 7,
            'note' => 'Second count',
        ], now()->subHour());
        createStockMovement($otherStore, $otherVariant, [
            'on_hand_delta' => 9,
            'on_hand_after' => 9,
            'note' => 'Another store',
        ], now());

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson('/api/vendor/inventory/movements')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        expect($response->json('data.0'))
            ->variant_id->toBe($secondVariant->id)
            ->type->toBe('adjustment')
            ->on_hand_delta->toBe(2)
            ->on_hand_after->toBe(7)
            ->note->toBe('Second count')
            ->actor_type->toBe('vendor');

        expect($response->json('data.1'))
            ->variant_id->toBe($firstVariant->id)
            ->on_hand_delta->toBe(1)
            ->note->toBe('First count');

        expect($response->json('data.0.created_at'))->toBe(now()->subHour()->toIso8601String());
    });

    it('filters the movements list by variant id', function () {
        $store = Store::factory()->active()->create();
        $variant = variantOfStore($store, onHand: 6);
        $otherVariant = variantOfStore($store, onHand: 7);

        createStockMovement($store, $variant, [
            'on_hand_delta' => 1,
            'on_hand_after' => 6,
            'note' => 'Wanted variant',
        ], now()->subHour());
        createStockMovement($store, $otherVariant, [
            'on_hand_delta' => 2,
            'on_hand_after' => 7,
            'note' => 'Other variant',
        ]);

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson("/api/vendor/inventory/movements?variant_id={$variant->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);

        expect($response->json('data.0'))
            ->variant_id->toBe($variant->id)
            ->note->toBe('Wanted variant');
    });

    it("filters the movements list by product, archived variants' rows too", function () {
        $store = Store::factory()->active()->create();
        $variant = variantOfStore($store, onHand: 6);
        $archivedVariant = ProductVariant::factory()->for($variant->product)->archived()->create([
            'attributes' => ['size' => 'S'],
            'options_signature' => 'size:s',
        ]);
        createStockMovement($store, $variant, [], now()->subHours(2));
        createStockMovement($store, $archivedVariant, [], now()->subHour());
        createStockMovement($store, variantOfStore($store, onHand: 7), []);

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson("/api/vendor/inventory/movements?product_id={$variant->product_id}");

        $response->assertOk()->assertJsonPath('meta.total', 2);
        expect($response->json('data.*.variant_id'))->toBe([$archivedVariant->id, $variant->id]);
    });

    it("lists nothing for another store's product", function () {
        $store = Store::factory()->active()->create();
        $otherStore = Store::factory()->active()->create();
        $otherVariant = variantOfStore($otherStore, onHand: 9);
        createStockMovement($store, variantOfStore($store, onHand: 6), []);
        createStockMovement($otherStore, $otherVariant, []);

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson("/api/vendor/inventory/movements?product_id={$otherVariant->product_id}");

        $response->assertOk()->assertJsonCount(0, 'data');
    });

    it('leaves out the movements that keep on_hand only when asked', function (int $onHandChanged, array $expectedTypes) {
        $store = Store::factory()->active()->create();
        $variant = variantOfStore($store, onHand: 6);
        $orderId = Order::factory()->for($store)->create()->id;
        createStockMovement($store, $variant, [], now()->subHours(5));
        createStockMovement($store, $variant, ['type' => 'reserve', 'order_id' => $orderId, 'on_hand_delta' => 0, 'reserved_delta' => 2], now()->subHours(4));
        createStockMovement($store, $variant, ['type' => 'commit', 'order_id' => $orderId, 'on_hand_delta' => -2, 'reserved_delta' => -2], now()->subHours(3));
        createStockMovement($store, $variant, ['type' => 'restock', 'order_id' => $orderId, 'on_hand_delta' => 2], now()->subHours(2));
        createStockMovement($store, $variant, ['type' => 'release', 'order_id' => $orderId, 'on_hand_delta' => 0, 'reserved_delta' => -1], now()->subHour());

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson("/api/vendor/inventory/movements?on_hand_changed={$onHandChanged}");

        $response->assertOk();
        expect($response->json('data.*.type'))->toBe($expectedTypes);
    })->with([
        'asked' => [1, ['restock', 'commit', 'adjustment']],
        'not asked' => [0, ['release', 'restock', 'commit', 'reserve', 'adjustment']],
    ]);

    it('combines the variant filter with the on_hand filter', function () {
        $store = Store::factory()->active()->create();
        $variant = variantOfStore($store, onHand: 6);
        $orderId = Order::factory()->for($store)->create()->id;
        $adjustment = createStockMovement($store, $variant, []);
        createStockMovement($store, $variant, ['type' => 'reserve', 'order_id' => $orderId, 'on_hand_delta' => 0, 'reserved_delta' => 2]);
        createStockMovement($store, variantOfStore($store, onHand: 7), []);

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson("/api/vendor/inventory/movements?variant_id={$variant->id}&on_hand_changed=1");

        $response->assertOk();
        expect($response->json('data.*.id'))->toBe([$adjustment->id]);
    });

    it('rejects an invalid movements filter with 422', function (string $query, string $errorField) {
        $store = Store::factory()->active()->create();

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson("/api/vendor/inventory/movements?{$query}");

        $response->assertStatus(422)->assertJsonValidationErrors($errorField);
    })->with([
        'a product id that is not a number' => ['product_id=abc', 'product_id'],
        'an on_hand_changed that is neither 1 nor 0' => ['on_hand_changed=yes', 'on_hand_changed'],
    ]);
});
