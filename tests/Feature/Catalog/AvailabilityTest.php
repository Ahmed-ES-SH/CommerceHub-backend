<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Stores\Models\Store;

describe('US4 AC4 NFR-PERF-2 variant availability', function () {
    it('AC4 reports available as on_hand minus reserved', function () {
        $store = Store::factory()->sellable()->create();
        $variant = ProductVariant::factory()
            ->for(Product::factory()->for($store)->active())
            ->withStock(10)
            ->withReserved(3)
            ->create();

        $this->getJson("/api/variants/availability?ids={$variant->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $variant->id)
            ->assertJsonPath('data.0.available', 7)
            ->assertJsonPath('data.0.purchasable', true);
    });

    it('AC4 sets purchasable only for an active variant of an active product in a sellable store', function (bool $purchasable, Closure $makeVariant) {
        $variant = $makeVariant();

        $this->getJson("/api/variants/availability?ids={$variant->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $variant->id)
            ->assertJsonPath('data.0.purchasable', $purchasable);
    })->with([
        'sellable store, active product, active variant' => [true, fn (): ProductVariant => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->active())
            ->create()],
        'archived variant' => [false, fn (): ProductVariant => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->active())
            ->archived()
            ->create()],
        'archived product' => [false, fn (): ProductVariant => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->archived())
            ->create()],
        'suspended store' => [false, fn (): ProductVariant => ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->suspended())->active())
            ->create()],
    ]);

    it('AC4 omits unknown variant ids instead of failing', function () {
        $store = Store::factory()->sellable()->create();
        $variant = ProductVariant::factory()
            ->for(Product::factory()->for($store)->active())
            ->create();

        $this->getJson("/api/variants/availability?ids={$variant->id},999999999")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.variant_id', $variant->id);
    });

    it('AC4 rejects invalid ids with a validation error', function (array $query) {
        $this->getJson('/api/variants/availability?'.http_build_query($query))
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('ids');
    })->with([
        'missing ids' => [[]],
        'non-numeric id' => [['ids' => 'abc']],
        'more than 50 ids' => [['ids' => implode(',', range(1, 51))]],
    ]);

    it('AC4 accepts up to 50 distinct ids, counting repeats once', function (string $ids) {
        $this->getJson('/api/variants/availability?ids='.$ids)->assertOk();
    })->with([
        'exactly 50 ids' => [implode(',', range(1, 50))],
        '51 copies of one id' => [implode(',', array_fill(0, 51, 1))],
    ]);

    it('NFR-PERF-2 throttles availability at 60 requests per minute per IP', function () {
        $store = Store::factory()->sellable()->create();
        $variant = ProductVariant::factory()
            ->for(Product::factory()->for($store)->active())
            ->create();
        $url = "/api/variants/availability?ids={$variant->id}";

        foreach (range(1, 60) as $attempt) {
            $this->getJson($url)->assertOk();
        }

        $this->getJson($url)->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });
});
