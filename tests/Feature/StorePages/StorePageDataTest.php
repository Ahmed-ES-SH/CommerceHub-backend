<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;

describe('US-PAGE-01 public page data', function () {
    it('sends the products, their categories and only the photos the published page uses', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create(['name' => 'Blue mug']);
        ProductVariant::factory()->for($product)->create();
        $used = ProductImage::factory()->for($product)->create();
        ProductImage::factory()->for($product)->create(['sort_order' => 1]);
        StorePage::factory()->for($store)->published([
            pageSection('hero', ['heading' => 'Acme', 'subheading' => 'Cups', 'image_key' => $used->object_key]),
        ])->create();

        $data = $this->getJson("/api/stores/{$store->slug}/page-data")->assertOk()->json('data');

        expect(array_keys($data))->toBe(['products', 'categories', 'photos'])
            ->and(array_column($data['products'], 'id'))->toBe([$product->id])
            ->and(array_column($data['categories'], 'product_ids', 'id'))->toBe([$product->category_id => [$product->id]])
            ->and(array_column($data['photos'], 'image_key'))->toBe([$used->object_key])
            ->and($data['photos'][0]['product_name'])->toBe('Blue mug');
    });

    it('sends a used photo of a hidden product without the name of the product', function () {
        $store = Store::factory()->sellable()->create();
        $archived = Product::factory()->for($store)->archived()->create(['name' => 'Old teapot']);
        $image = ProductImage::factory()->for($archived)->create();
        StorePage::factory()->for($store)->published([
            pageSection('text_image', ['body' => 'Fired here.', 'image_key' => $image->object_key]),
        ])->create();

        $response = $this->getJson("/api/stores/{$store->slug}/page-data")->assertOk()
            ->assertJsonPath('data.photos.0.product_id', $archived->id)
            ->assertJsonPath('data.photos.0.product_name', null)
            ->assertJsonPath('data.products', []);

        expect($response->getContent())->not->toContain('Old teapot');
    });

    it('counts the picks of the published page only, never of the draft', function () {
        $store = Store::factory()->sellable()->create();
        $ids = insertActiveProducts($store, 202);
        $archived = Product::factory()->for($store)->archived()->create();
        $draftPhoto = ProductImage::factory()->for($archived)->create();
        StorePage::factory()->for($store)->create([
            'published_sections' => [pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$ids[0]]])],
            'draft_sections' => [
                pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$ids[1]]]),
                pageSection('text_image', ['body' => 'Fired here.', 'image_key' => $draftPhoto->object_key]),
            ],
        ]);

        $data = $this->getJson("/api/stores/{$store->slug}/page-data")->assertOk()->json('data');

        expect(array_column($data['products'], 'id'))->toBe([...array_reverse(array_slice($ids, 2)), $ids[0]])
            ->and($data['photos'])->toBe([]);
    });

    it('never sends another store\'s product or photo that the published page names', function () {
        $store = Store::factory()->sellable()->create();
        $otherStore = Store::factory()->sellable()->create();
        $active = Product::factory()->for($otherStore)->active()->create();
        $image = ProductImage::factory()->for($active)->create();
        StorePage::factory()->for($store)->published([
            pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$active->id]]),
            pageSection('hero', ['heading' => 'Acme', 'subheading' => 'Cups', 'image_key' => $image->object_key]),
        ])->create();

        $this->getJson("/api/stores/{$store->slug}/page-data")->assertOk()
            ->assertExactJson(['data' => ['products' => [], 'categories' => [], 'photos' => []]]);
    });

    it('answers a store without a page row and creates none', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create();
        ProductVariant::factory()->for($product)->create();

        $this->getJson("/api/stores/{$store->slug}/page-data")->assertOk()
            ->assertJsonPath('data.products.0.id', $product->id)
            ->assertJsonPath('data.photos', []);

        $this->assertDatabaseCount('store_pages', 0);
    });

    it('skips what a badly stored page picks instead of failing', function () {
        $store = Store::factory()->sellable()->create();
        StorePage::factory()->for($store)->published([
            'not a section',
            null,
            ['type' => 'hero'],
            ['type' => 'hero', 'props' => 'none'],
            ['props' => ['product_ids' => [1]]],
            pageSection('hero', ['image_key' => ['a list']]),
            pageSection('featured_products', ['product_ids' => 'one']),
            pageSection('featured_products', ['product_ids' => ['first' => 'abc', 'second' => 1.5, 'third' => null]]),
            pageSection('categories_grid', ['category_ids' => [['nested'], 'abc', 1e30]]),
        ])->create();

        $this->getJson("/api/stores/{$store->slug}/page-data")->assertOk()
            ->assertExactJson(['data' => ['products' => [], 'categories' => [], 'photos' => []]]);
    });

    it('answers 404 STORE_UNAVAILABLE for a store that shoppers cannot visit', function (string $state) {
        $store = Store::factory()->{$state}()->create();

        $this->getJson("/api/stores/{$store->slug}/page-data")->assertNotFound()->assertJsonPath('code', 'STORE_UNAVAILABLE');
    })->with(['pending', 'suspended']);

    it('answers 404 for an unknown store', function () {
        $this->getJson('/api/stores/unknown-store/page-data')->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('US-PAGE-01 the cost of the goods', function () {
    it('runs as many queries for a large page as for a small one', function (Closure $read) {
        $store = Store::factory()->sellable()->create();
        $sections = [];
        $addGoods = function () use ($store, &$sections): void {
            $category = Category::factory()->subcategory()->create();
            $unused = Category::factory()->subcategory()->create();
            $active = Product::factory()->for($store)->active()->create(['category_id' => $category->id]);
            ProductVariant::factory()->for($active)->create();
            ProductImage::factory()->for($active)->create();
            $archived = Product::factory()->for($store)->archived()->create();
            $image = ProductImage::factory()->for($archived)->create();
            $sections[] = pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$active->id, $archived->id]]);
            $sections[] = pageSection('categories_grid', ['category_ids' => [$category->id, $unused->id]]);
            $sections[] = pageSection('text_image', ['body' => 'Fired here.', 'image_key' => $image->object_key]);
            StorePage::query()->updateOrCreate(
                ['store_id' => $store->id],
                ['draft_sections' => $sections, 'published_sections' => $sections],
            );
        };
        $countQueries = function () use ($read, $store): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $read($store)->assertOk();

            return count(DB::getQueryLog());
        };
        $addGoods();
        $forSmall = $countQueries();

        foreach (range(1, 4) as $time) {
            $addGoods();
        }

        expect($countQueries())->toBe($forSmall);
    })->with([
        'the seller' => [fn (Store $store) => test()->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/page')],
        'a shopper' => [fn (Store $store) => test()->getJson("/api/stores/{$store->slug}/page-data")],
    ]);
});
