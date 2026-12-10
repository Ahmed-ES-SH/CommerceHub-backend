<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Stores\Models\Store;

/**
 * Attaches one in-stock variant so the product renders a price in its ProductCard.
 */
function searchTestWithVariant(Product $product): Product
{
    ProductVariant::factory()->for($product)->withStock(3)->create();

    return $product;
}

describe('US4 US-DISC-01 FR-015 global search', function () {
    it('AC1 returns only active products of sellable non-sandbox stores', function () {
        $store = Store::factory()->sellable()->create();
        $listed = searchTestWithVariant(Product::factory()->for($store)->active()->create(['name' => 'Hoodie']));
        searchTestWithVariant(Product::factory()->for($store)->create(['name' => 'Hoodie Draft']));
        searchTestWithVariant(Product::factory()->for($store)->archived()->create(['name' => 'Hoodie Archived']));
        searchTestWithVariant(Product::factory()->for(Store::factory()->suspended())->active()->create(['name' => 'Hoodie Suspended Store']));
        searchTestWithVariant(Product::factory()->for(Store::factory()->pending())->active()->create(['name' => 'Hoodie Pending Store']));
        searchTestWithVariant(Product::factory()->for(Store::factory()->sellable()->sandbox())->active()->create(['name' => 'Hoodie Sandbox Store']));

        $response = $this->getJson('/api/search?q=hoodie')->assertOk();

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$listed->id]);
    });

    it('AC1 returns ProductCard keys with the store slug and name', function () {
        $store = Store::factory()->sellable()->create(['name' => 'Acme Goods']);
        $product = Product::factory()->for($store)->active()->create(['name' => 'Hoodie', 'slug' => 'hoodie']);
        ProductVariant::factory()->for($product)->withStock(3)->create([
            'price_cents' => 2500,
            'compare_at_price_cents' => 3000,
        ]);

        $response = $this->getJson('/api/search?q=hoodie')->assertOk()
            ->assertJsonStructure(['data' => ['*' => [
                'id', 'slug', 'name', 'price_from_cents', 'compare_at_from_cents', 'image',
                'store' => ['slug', 'name'],
            ]]]);

        $response->assertJsonPath('data.0.name', 'Hoodie')
            ->assertJsonPath('data.0.price_from_cents', 2500)
            ->assertJsonPath('data.0.compare_at_from_cents', 3000)
            ->assertJsonPath('data.0.image', null)
            ->assertJsonPath('data.0.store.slug', $store->slug)
            ->assertJsonPath('data.0.store.name', 'Acme Goods');
    });

    it('AC1 orders results by name similarity, not by id or name', function () {
        $store = Store::factory()->sellable()->create();
        searchTestWithVariant(Product::factory()->for($store)->active()->create(['name' => 'Hoodie Zip']));
        searchTestWithVariant(Product::factory()->for($store)->active()->create(['name' => 'Hoodie']));
        searchTestWithVariant(Product::factory()->for($store)->active()->create(['name' => 'Aaa Hoodie Deluxe Extra Long']));

        $response = $this->getJson('/api/search?q=hoodie')->assertOk();

        expect(collect($response->json('data'))->pluck('name')->all())
            ->toBe(['Hoodie', 'Hoodie Zip', 'Aaa Hoodie Deluxe Extra Long']);
    });

    it('R16 treats LIKE wildcards in the query as literal characters', function (string $query) {
        searchTestWithVariant(Product::factory()->for(Store::factory()->sellable())->active()->create(['name' => 'Abc Shirt']));

        $this->getJson('/api/search?q='.urlencode($query))
            ->assertOk()
            ->assertJsonCount(0, 'data');
    })->with([
        'underscore' => ['a_c'],
        'percent' => ['%%'],
    ]);

    it('keeps the search term in the pagination links', function () {
        Product::factory()->count(21)->for(Store::factory()->sellable())->active()
            ->sequence(fn ($sequence): array => ['name' => "Hoodie {$sequence->index}"])
            ->create();

        $nextPageUrl = $this->getJson('/api/search?q=hoodie')->assertOk()->json('links.next');

        expect($nextPageUrl)->toContain('q=hoodie')->toContain('page=2');
        $this->getJson($nextPageUrl)->assertOk()->assertJsonCount(1, 'data');
    });

    it('AC1 returns matching products from two stores with their store names', function () {
        $acme = Store::factory()->sellable()->create(['name' => 'Acme Goods']);
        $bolt = Store::factory()->sellable()->create(['name' => 'Bolt Supply']);
        searchTestWithVariant(Product::factory()->for($acme)->active()->create(['name' => 'Hoodie']));
        searchTestWithVariant(Product::factory()->for($bolt)->active()->create(['name' => 'Hoodie Zip']));

        $response = $this->getJson('/api/search?q=hoodie')->assertOk();

        $results = collect($response->json('data'))->keyBy('store.slug');

        expect($results)->toHaveCount(2)
            ->and($results[$acme->slug]['store']['name'])->toBe('Acme Goods')
            ->and($results[$bolt->slug]['store']['name'])->toBe('Bolt Supply');
    });

    it('FR-015 rejects a missing or one-character query', function (?string $query) {
        $url = $query === null ? '/api/search' : '/api/search?q='.urlencode($query);

        $this->getJson($url)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('q');
    })->with([
        'missing q' => [null],
        'one character' => ['h'],
    ]);

    it('throttles the 61st search request per minute', function () {
        $responses = [];

        for ($attempt = 1; $attempt <= 61; $attempt++) {
            $responses[] = $this->getJson('/api/search?q=hoodie');
        }

        $responses[0]->assertOk();
        $responses[60]->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });
});
