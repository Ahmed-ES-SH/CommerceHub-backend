<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** An open store with this name that has one active product in the category. */
function directoryStoreSelling(Category $category, string $name, ?Store $store = null): Store
{
    $store ??= Store::factory()->sellable()->create(['name' => $name]);
    Product::factory()->for($store)->for($category)->active()->create();

    return $store;
}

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

    it('builds a window of up to three products per store, featured first, keyed by slug', function () {
        $acme = Store::factory()->sellable()->create(['slug' => 'acme']);
        $plainOld = Product::factory()->for($acme)->active()->create();
        $plainNew = Product::factory()->for($acme)->active()->create();
        $featuredOld = Product::factory()->for($acme)->active()->featured(now()->subDays(2))->create();
        $featuredNew = Product::factory()->for($acme)->active()->featured(now()->subDays(1))->create();
        Product::factory()->for($acme)->create();

        $bolt = Store::factory()->sellable()->create(['slug' => 'bolt']);
        $boltProduct = Product::factory()->for($bolt)->active()->create();
        Store::factory()->sellable()->create(['slug' => 'empty']);

        $response = $this->getJson('/api/home')->assertOk();
        $windows = $response->json('data.windows');

        expect(array_keys($windows))->toEqualCanonicalizing(['acme', 'bolt', 'empty'])
            ->and(collect($windows['acme'])->pluck('id')->all())->toBe([$featuredNew->id, $featuredOld->id, $plainNew->id])
            ->and(collect($windows['bolt'])->pluck('id')->all())->toBe([$boltProduct->id])
            ->and($windows['empty'])->toBe([]);
    });

    it('sets street_open to the first store slug', function () {
        Store::factory()->sellable()->create(['slug' => 'older-store']);
        Store::factory()->sellable()->create(['slug' => 'newest-store']);

        $this->getJson('/api/home')->assertOk()
            ->assertJsonPath('data.stores.0.slug', 'newest-store')
            ->assertJsonPath('data.street_open', 'newest-store');
    });

    it('returns an empty windows object and a null street_open when there are no stores', function () {
        $response = $this->getJson('/api/home')->assertOk();

        expect($response->json('data.street_open'))->toBeNull()
            ->and($response->getContent())->toContain('"windows":{}');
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

    it('includes the store theme as an object on store cards, empty when unset', function () {
        Store::factory()->sellable()->create(['name' => 'Acme', 'slug' => 'acme', 'theme' => ['primary_color' => '#112233']]);
        Store::factory()->sellable()->create(['name' => 'Plain', 'slug' => 'plain']);

        $response = $this->getJson('/api/stores')->assertOk()
            ->assertJsonPath('data.0.theme.primary_color', '#112233');

        expect($response->getContent())->toContain('"theme":{}');
    });

    it('counts only publicly listed products in the store card product_count', function () {
        $store = Store::factory()->sellable()->create();
        Product::factory()->for($store)->active()->count(2)->create();
        Product::factory()->for($store)->create();
        Product::factory()->for($store)->archived()->create();

        $this->getJson('/api/stores')->assertOk()
            ->assertJsonPath('data.0.product_count', 2);
    });

    it('loads the product count on the store page card', function () {
        $store = Store::factory()->sellable()->create();
        Product::factory()->for($store)->active()->create();
        Product::factory()->for($store)->create();

        $this->getJson("/api/stores/{$store->slug}")->assertOk()
            ->assertJsonPath('data.store.product_count', 1);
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

describe('US4 US-DISC-02 store directory by category', function () {
    beforeEach(function () {
        $root = Category::factory()->create(['slug' => 'apparel']);
        $hoodies = Category::factory()->create(['parent_id' => $root->id, 'slug' => 'hoodies']);
        $shirts = Category::factory()->create(['parent_id' => $root->id]);
        $mugs = Category::factory()->subcategory()->create();
        Category::factory()->create(['slug' => 'empty']);

        directoryStoreSelling($hoodies, 'Bravo');
        directoryStoreSelling($shirts, 'Alpha');
        directoryStoreSelling($mugs, 'Mugs only');
        Product::factory()->for(Store::factory()->sellable()->create(['name' => 'Not on sale']))->for($hoodies)->create();
        Product::factory()->for(Store::factory()->sellable()->create(['name' => 'Put away']))->for($hoodies)->archived()->create();
        directoryStoreSelling($hoodies, 'Suspended', Store::factory()->suspended()->create());
        directoryStoreSelling($hoodies, 'Sandbox', Store::factory()->sellable()->sandbox()->create());
    });

    it('lists the open stores that sell an active product in the category, by name', function (string $category, array $names) {
        $this->getJson("/api/stores?category={$category}")->assertOk()
            ->assertJsonPath('data.*.name', $names)
            ->assertJsonPath('meta.total', count($names))
            ->assertJsonPath('meta.all_total', 5);
    })->with([
        'a subcategory' => ['hoodies', ['Bravo']],
        'a root category with its subcategories' => ['apparel', ['Alpha', 'Bravo']],
        'a category nobody sells in' => ['empty', []],
        'an unknown category' => ['no-such-category', []],
        'an empty parameter' => ['', ['Alpha', 'Bravo', 'Mugs only', 'Not on sale', 'Put away']],
    ]);

    it('counts all of a store\'s listed products, not only the category\'s', function () {
        $store = Store::query()->where('name', 'Bravo')->sole();
        Product::factory()->for($store)->active()->create();

        $this->getJson('/api/stores?category=hoodies')->assertOk()
            ->assertJsonPath('data.0.product_count', 2);
    });

    it('answers 422 for a badly written category', function (string $query) {
        $this->getJson("/api/stores?{$query}")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('category');
    })->with([
        'capitals' => ['category=Apparel'],
        'a space' => ['category=apparel%20wear'],
        'a list' => ['category[]=apparel'],
    ]);

    it('pages the filtered stores and keeps the category in the links', function () {
        $hoodies = Category::query()->where('slug', 'hoodies')->sole();
        foreach (range(1, 24) as $number) {
            directoryStoreSelling($hoodies, sprintf('Shop %02d', $number));
        }

        $first = $this->getJson('/api/stores?category=hoodies')->assertOk()
            ->assertJsonCount(24, 'data')
            ->assertJsonPath('meta.total', 25)
            ->assertJsonPath('meta.all_total', 29);

        expect($first->json('links.next'))->toContain('category=hoodies');

        $this->getJson($first->json('links.next'))->assertOk()
            ->assertJsonPath('data.*.name', ['Shop 24'])
            ->assertJsonPath('meta.all_total', 29);
    });

    it('reads a page that is no page number as the first', function (string $page) {
        $this->getJson("/api/stores?category=apparel&page={$page}")->assertOk()
            ->assertJsonPath('meta.current_page', 1)
            ->assertJsonCount(2, 'data');
    })->with(['zero' => ['0'], 'a word' => ['last']]);

    it('runs as many queries for many stores as for few', function (string $path) {
        $hoodies = Category::query()->where('slug', 'hoodies')->sole();
        $countQueries = function () use ($path): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($path)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $forFew = $countQueries();

        foreach (range(1, 6) as $number) {
            directoryStoreSelling($hoodies, "Shop {$number}");
        }

        expect($countQueries())->toBe($forFew);
    })->with([
        'every store' => '/api/stores',
        'one category' => '/api/stores?category=apparel',
    ]);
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

    it('sets default_variant_id to the first in-stock active variant by position then id', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create();
        ProductVariant::factory()->for($product)->create([
            'attributes' => ['Size' => 'S'], 'options_signature' => 'size:s', 'position' => 0,
        ]);
        ProductVariant::factory()->for($product)->archived()->withStock(5)->create([
            'attributes' => ['Size' => 'M'], 'options_signature' => 'size:m', 'position' => 0,
        ]);
        $expected = ProductVariant::factory()->for($product)->withStock(1)->create([
            'attributes' => ['Size' => 'L'], 'options_signature' => 'size:l', 'position' => 1,
        ]);
        ProductVariant::factory()->for($product)->withStock(5)->create([
            'attributes' => ['Size' => 'XL'], 'options_signature' => 'size:xl', 'position' => 1,
        ]);

        $this->getJson("/api/stores/{$store->slug}/products")->assertOk()
            ->assertJsonPath('data.0.default_variant_id', $expected->id);
    });

    it('returns a null default_variant_id when no variant has stock', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create();
        ProductVariant::factory()->for($product)->create();

        $this->getJson("/api/stores/{$store->slug}/products")->assertOk()
            ->assertJsonPath('data.0.default_variant_id', null);
    });

    it('sets has_options when the product has more than one non-archived variant', function () {
        $store = Store::factory()->sellable()->create();
        $single = Product::factory()->for($store)->active()->create();
        ProductVariant::factory()->for($single)->withStock(1)->create([
            'attributes' => ['Size' => 'S'], 'options_signature' => 'size:s',
        ]);
        ProductVariant::factory()->for($single)->archived()->create([
            'attributes' => ['Size' => 'M'], 'options_signature' => 'size:m',
        ]);
        $multiple = Product::factory()->for($store)->active()->create();
        ProductVariant::factory()->for($multiple)->withStock(1)->create([
            'attributes' => ['Size' => 'S'], 'options_signature' => 'size:s',
        ]);
        ProductVariant::factory()->for($multiple)->withStock(1)->create([
            'attributes' => ['Size' => 'M'], 'options_signature' => 'size:m',
        ]);

        $cards = collect($this->getJson("/api/stores/{$store->slug}/products")->assertOk()->json('data'))->keyBy('id');

        expect($cards[$single->id]['has_options'])->toBeFalse()
            ->and($cards[$multiple->id]['has_options'])->toBeTrue();
    });

    it('adds width, height and alt text to the product card image', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create();
        ProductImage::factory()->for($product)->create(['width' => 800, 'height' => 600, 'alt_text' => 'Red hoodie']);
        ProductVariant::factory()->for($product)->withStock(1)->create();

        $response = $this->getJson("/api/stores/{$store->slug}/products")->assertOk();

        expect($response->json('data.0.image'))->toHaveKeys(['urls', 'width', 'height', 'alt_text'])
            ->and($response->json('data.0.image.width'))->toBe(800)
            ->and($response->json('data.0.image.height'))->toBe(600)
            ->and($response->json('data.0.image.alt_text'))->toBe('Red hoodie');
    });

    it('includes the store theme on product cards', function () {
        $store = Store::factory()->sellable()->create(['theme' => ['primary_color' => '#112233']]);
        $product = Product::factory()->for($store)->active()->create();
        ProductVariant::factory()->for($product)->withStock(1)->create();

        $this->getJson("/api/stores/{$store->slug}/products")->assertOk()
            ->assertJsonPath('data.0.store.theme.primary_color', '#112233');
    });

    it('includes the category Arabic name on the product page', function () {
        $root = Category::factory()->create();
        $category = Category::factory()->create(['parent_id' => $root->id, 'name' => 'Hoodies', 'name_ar' => 'ملابس صوفية']);
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create(['category_id' => $category->id]);
        ProductVariant::factory()->for($product)->withStock(1)->create();

        $this->getJson("/api/stores/{$store->slug}/products/{$product->slug}")->assertOk()
            ->assertJsonPath('data.category.name', 'Hoodies')
            ->assertJsonPath('data.category.name_ar', 'ملابس صوفية');
    });

    it('includes width and height on product page images', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create();
        ProductImage::factory()->for($product)->create(['width' => 1200, 'height' => 900]);
        ProductVariant::factory()->for($product)->withStock(1)->create();

        $this->getJson("/api/stores/{$store->slug}/products/{$product->slug}")->assertOk()
            ->assertJsonPath('data.images.0.width', 1200)
            ->assertJsonPath('data.images.0.height', 900);
    });

    it('sends each product page image with its id and without its storage key', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create();
        $image = ProductImage::factory()->for($product)->create();
        ProductVariant::factory()->for($product)->withStock(1)->create();

        $response = $this->getJson("/api/stores/{$store->slug}/products/{$product->slug}")->assertOk()
            ->assertJsonPath('data.images.0.id', $image->id);

        expect(array_keys($response->json('data.images.0')))->toEqualCanonicalizing(['id', 'urls', 'width', 'height', 'alt_text', 'sort_order']);
    });

    it('includes the store theme and product count on the product page store card', function () {
        $store = Store::factory()->sellable()->create(['theme' => ['primary_color' => '#445566']]);
        $product = Product::factory()->for($store)->active()->create();
        Product::factory()->for($store)->create();
        ProductVariant::factory()->for($product)->withStock(1)->create();

        $this->getJson("/api/stores/{$store->slug}/products/{$product->slug}")->assertOk()
            ->assertJsonPath('data.store.theme.primary_color', '#445566')
            ->assertJsonPath('data.store.product_count', 1);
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
