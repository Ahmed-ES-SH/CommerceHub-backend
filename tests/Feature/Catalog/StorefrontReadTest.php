<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Str;

describe('US4 AC2 FR-016 US-DISC-02 public home', function () {
    it('lists only approved featured products of sellable stores, newest first, capped at twelve', function () {
        $store = Store::factory()->sellable()->create();
        $suspendedStore = Store::factory()->suspended()->create();
        $featuredNames = [];

        foreach (range(1, 13) as $rank) {
            $product = Product::factory()->for($store)->active()->featured(now()->subDays($rank))->create([
                'name' => sprintf('Featured Product %02d', $rank),
            ]);
            ProductVariant::factory()->for($product)->withStock(5)->create();
            $featuredNames[] = $product->name;
        }

        Product::factory()->for($store)->active()->nominated()->create(['name' => 'Nominated Product']);
        Product::factory()->for($store)->featured(now())->create(['name' => 'Draft Featured']);
        Product::factory()->for($suspendedStore)->active()->featured(now())->create(['name' => 'Suspended Featured']);

        $response = $this->getJson('/api/home')->assertOk();

        $names = collect($response->json('data.featured'))->pluck('name');

        expect($response->json('data.featured'))->toHaveCount(12)
            ->and($names->all())->toBe(array_slice($featuredNames, 0, 12))
            ->and($names)->not->toContain('Nominated Product')
            ->and($names)->not->toContain('Draft Featured')
            ->and($names)->not->toContain('Suspended Featured');
    });

    it('lists only sellable stores with a logo-less store card and name initials', function () {
        Store::factory()->sellable()->create(['name' => 'Acme Goods', 'slug' => 'acme-goods']);
        Store::factory()->suspended()->create();
        Store::factory()->pending()->create();
        Store::factory()->sellable()->sandbox()->create();

        $response = $this->getJson('/api/home')->assertOk();

        $stores = $response->json('data.stores');

        expect($stores)->toHaveCount(1)
            ->and($stores[0])->toHaveKeys(['id', 'slug', 'name', 'description', 'logo', 'initials'])
            ->and($stores[0]['slug'])->toBe('acme-goods')
            ->and($stores[0]['logo'])->toBeNull()
            ->and($stores[0]['initials'])->toBe('AG');
    });
});

describe('US4 FR-017 US-DISC-02 store directory and storefront', function () {
    it('lists only sellable stores in the paginated directory, by name', function () {
        Store::factory()->sellable()->create(['name' => 'Beta Shop', 'slug' => 'beta-shop']);
        Store::factory()->sellable()->create(['name' => 'Alpha Shop', 'slug' => 'alpha-shop']);
        Store::factory()->suspended()->create();
        Store::factory()->pending()->create();
        Store::factory()->sellable()->sandbox()->create();

        $response = $this->getJson('/api/stores')->assertOk()
            ->assertJsonStructure(['data' => [['id', 'slug', 'name', 'description', 'logo', 'initials']], 'links', 'meta']);

        expect(collect($response->json('data'))->pluck('slug')->all())->toBe(['alpha-shop', 'beta-shop'])
            ->and($response->json('meta.total'))->toBe(2);
    });

    it('returns the published store page sections and theme', function () {
        $store = Store::factory()->sellable()->create([
            'name' => 'Acme Goods',
            'slug' => 'acme-goods',
            'theme' => ['primary_color' => '#112233'],
        ]);
        $published = [['id' => (string) Str::uuid(), 'type' => 'hero', 'props' => ['headline' => 'Welcome']]];
        $draft = [['id' => (string) Str::uuid(), 'type' => 'hero', 'props' => ['headline' => 'Draft only']]];
        StorePage::factory()->for($store)->create([
            'draft_sections' => $draft,
            'published_sections' => $published,
            'published_at' => now(),
        ]);

        $response = $this->getJson("/api/stores/{$store->slug}")->assertOk()
            ->assertJsonPath('data.store.slug', 'acme-goods')
            ->assertJsonPath('data.store.theme.primary_color', '#112233');

        expect($response->json('data.page.sections'))->toEqual($published)
            ->and($response->json('data.page.published_at'))->not->toBeNull();
    });

    it('answers STORE_UNAVAILABLE with the store summary for a suspended store', function () {
        Store::factory()->suspended()->create(['name' => 'Closed Store', 'slug' => 'closed-store']);

        $this->getJson('/api/stores/closed-store')->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE')
            ->assertJsonPath('details.store.slug', 'closed-store')
            ->assertJsonPath('details.store.name', 'Closed Store');
    });

    it('answers NOT_FOUND for an unknown store slug', function () {
        $this->getJson('/api/stores/unknown-store')->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('US4 US-DISC-03 store product list and product page', function () {
    it('lists only active products of the store', function () {
        $store = Store::factory()->sellable()->create();
        $otherStore = Store::factory()->sellable()->create();
        $active = Product::factory()->for($store)->active()->create();
        Product::factory()->for($store)->create();
        Product::factory()->for($store)->archived()->create();
        Product::factory()->for($otherStore)->active()->create();

        $response = $this->getJson("/api/stores/{$store->slug}/products")->assertOk();

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$active->id]);
    });

    it('filters the store product list by category slug', function () {
        $store = Store::factory()->sellable()->create();
        $root = Category::factory()->create();
        $hoodies = Category::factory()->create(['parent_id' => $root->id]);
        $shirts = Category::factory()->create(['parent_id' => $root->id]);
        $inCategory = Product::factory()->for($store)->active()->create(['category_id' => $hoodies->id]);
        Product::factory()->for($store)->active()->create(['category_id' => $shirts->id]);

        $response = $this->getJson("/api/stores/{$store->slug}/products?category={$hoodies->slug}")->assertOk();

        expect(collect($response->json('data'))->pluck('id')->all())->toBe([$inCategory->id]);
    });

    it('includes subcategory products when filtering by a top-level category', function () {
        $store = Store::factory()->sellable()->create();
        $apparel = Category::factory()->create();
        $hoodie = Product::factory()->for($store)->active()->create(['category_id' => Category::factory()->create(['parent_id' => $apparel->id])->id]);
        $shirt = Product::factory()->for($store)->active()->create(['category_id' => Category::factory()->create(['parent_id' => $apparel->id])->id]);
        Product::factory()->for($store)->active()->create();

        $response = $this->getJson("/api/stores/{$store->slug}/products?category={$apparel->slug}")->assertOk();

        expect(collect($response->json('data'))->pluck('id')->sort()->values()->all())->toBe([$hoodie->id, $shirt->id]);
    });

    it('returns no products for an unknown category slug', function () {
        $store = Store::factory()->sellable()->create();
        Product::factory()->for($store)->active()->create();

        $this->getJson("/api/stores/{$store->slug}/products?category=no-such-category")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });

    it('hides stock fields and archived variants on a product page', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create(['slug' => 'classic-hoodie']);
        $activeVariant = ProductVariant::factory()->for($product)->withStock(10)->create(['sku' => 'HOODIE-RED-M']);
        ProductVariant::factory()->for($product)->archived()->create([
            'sku' => 'HOODIE-OLD',
            'attributes' => ['Size' => 'XL'],
            'options_signature' => 'size:xl',
            'position' => 1,
        ]);

        $response = $this->getJson("/api/stores/{$store->slug}/products/{$product->slug}")->assertOk();

        $variants = $response->json('data.variants');

        expect($variants)->toHaveCount(1)
            ->and($variants[0]['sku'])->toBe($activeVariant->sku)
            ->and($variants[0])->toHaveKeys(['id', 'sku', 'attributes', 'price_cents', 'compare_at_price_cents', 'position'])
            ->not->toHaveKey('on_hand')
            ->not->toHaveKey('reserved')
            ->not->toHaveKey('available');
    });

    it('answers NOT_FOUND for an archived product', function () {
        $store = Store::factory()->sellable()->create();
        Product::factory()->for($store)->archived()->create(['slug' => 'retired-product']);

        $this->getJson("/api/stores/{$store->slug}/products/retired-product")->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('answers STORE_UNAVAILABLE for a product of a suspended store', function () {
        $store = Store::factory()->suspended()->create(['name' => 'Closed Store', 'slug' => 'closed-store']);
        Product::factory()->for($store)->active()->create(['slug' => 'hidden-product']);

        $this->getJson('/api/stores/closed-store/products/hidden-product')->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE')
            ->assertJsonPath('details.store.slug', 'closed-store');
    });
});

describe('US4 FR-CA-3 category tree', function () {
    it('returns a two-level tree of active categories only', function () {
        $root = Category::factory()->create(['name' => 'Apparel', 'name_ar' => 'ملابس', 'slug' => 'apparel']);
        Category::factory()->create(['parent_id' => $root->id, 'name' => 'Hoodies', 'name_ar' => 'ملابس صوفية', 'slug' => 'hoodies']);
        Category::factory()->inactive()->create(['parent_id' => $root->id, 'name' => 'Retired', 'slug' => 'retired']);
        $inactiveRoot = Category::factory()->inactive()->create(['name' => 'Hidden Root', 'slug' => 'hidden-root']);
        Category::factory()->create(['parent_id' => $inactiveRoot->id, 'name' => 'Hidden Child', 'slug' => 'hidden-child']);

        $response = $this->getJson('/api/categories')->assertOk();

        $tree = $response->json('data');

        expect($tree)->toHaveCount(1)
            ->and($tree[0])->toHaveKeys(['id', 'slug', 'name', 'name_ar', 'children'])
            ->and($tree[0]['slug'])->toBe('apparel')
            ->and($tree[0]['name_ar'])->toBe('ملابس')
            ->and($tree[0]['children'])->toHaveCount(1)
            ->and($tree[0]['children'][0]['slug'])->toBe('hoodies')
            ->and($tree[0]['children'][0]['name_ar'])->toBe('ملابس صوفية');
    });
});
