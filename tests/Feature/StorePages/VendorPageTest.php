<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\StorePages\Actions\SavePageDraft;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Actions\CreateStore;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

function showVendorPage(Store $store): TestResponse
{
    return test()->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/page');
}

describe('US-PAGE-01 the seller reads the landing page', function () {
    it('answers the draft, the published page, the version and the goods', function () {
        $store = Store::factory()->sellable()->create();
        $category = Category::factory()->subcategory()->create(['name' => 'Mugs', 'name_ar' => 'أكواب', 'slug' => 'mugs']);
        $product = Product::factory()->for($store)->active()->create(['name' => 'Blue mug', 'category_id' => $category->id]);
        ProductVariant::factory()->for($product)->create();
        $image = ProductImage::factory()->for($product)->create(['width' => 800, 'height' => 600, 'alt_text' => 'A blue mug']);
        $draft = [pageSection('hero', ['heading' => 'New', 'subheading' => 'Cups', 'image_key' => $image->object_key])];
        $published = [pageSection('product_grid', ['heading' => 'All products', 'show_filter' => true])];
        StorePage::factory()->for($store)->create([
            'draft_sections' => $draft,
            'published_sections' => $published,
            'published_at' => '2026-12-20 09:00:00',
            'draft_version' => 4,
            'draft_saved_at' => '2026-12-27 14:30:00',
            'created_at' => '2026-12-01 09:00:00',
        ]);

        $data = showVendorPage($store)->assertOk()->json('data');

        expect(Arr::except($data, 'goods'))->toEqual([
            'draft_sections' => $draft,
            'published_sections' => $published,
            'schema_version' => 1,
            'published_at' => '2026-12-20T09:00:00+00:00',
            'draft_version' => 4,
            'draft_saved_at' => '2026-12-27T14:30:00+00:00',
            'is_published_by_seller' => true,
        ])
            ->and(array_keys($data['goods']))->toBe(['products', 'categories', 'photos', 'hidden_products', 'unused_categories'])
            ->and(array_column($data['goods']['products'], 'id'))->toBe([$product->id])
            ->and(array_keys($data['goods']['products'][0]))->toBe([
                'id', 'slug', 'name', 'price_from_cents', 'compare_at_from_cents', 'image', 'store', 'default_variant_id', 'has_options',
            ])
            ->and($data['goods']['categories'])->toBe([
                ['id' => $category->id, 'slug' => 'mugs', 'name' => 'Mugs', 'name_ar' => 'أكواب', 'product_ids' => [$product->id]],
            ])
            ->and(Arr::except($data['goods']['photos'][0], 'urls'))->toBe([
                'image_key' => $image->object_key,
                'width' => 800,
                'height' => 600,
                'alt_text' => 'A blue mug',
                'product_id' => $product->id,
                'product_name' => 'Blue mug',
            ])
            ->and(array_keys($data['goods']['photos'][0]['urls']))->toBe([400, 800, 1600])
            ->and($data['goods']['hidden_products'])->toBe([])
            ->and($data['goods']['unused_categories'])->toBe([]);
    });

    it('answers an empty, never published page to a store without a row and creates none', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create();
        ProductVariant::factory()->for($product)->create();

        $data = showVendorPage($store)->assertOk()->json('data');

        expect(Arr::except($data, 'goods'))->toBe([
            'draft_sections' => [],
            'published_sections' => [],
            'schema_version' => 1,
            'published_at' => null,
            'draft_version' => 1,
            'draft_saved_at' => null,
            'is_published_by_seller' => false,
        ])
            ->and(array_column($data['goods']['products'], 'id'))->toBe([$product->id]);
        $this->assertDatabaseCount('store_pages', 0);
    });

    it('counts the page as published by the seller only once a changed draft was published', function () {
        Queue::fake();
        $this->freezeSecond();
        $owner = User::factory()->create();
        $store = app(CreateStore::class)->handle($owner, 'Acme', 'acme', 'Cups and saucers.');
        $isPublishedBySeller = fn (): bool => showVendorPage($store)->assertOk()->json('data.is_published_by_seller');
        $publish = fn (int $version): TestResponse => test()->actingAs($owner)
            ->postJson('/api/vendor/page/publish', ['draft_version_seen' => $version])->assertOk();

        expect($isPublishedBySeller())->toBeFalse();

        $this->travel(1)->minutes();
        $publish(1)->assertJsonPath('data.is_published_by_seller', false);
        app(SavePageDraft::class)->handle($store, [pageSection('banner', ['text' => 'Mine'])], 1);

        expect($isPublishedBySeller())->toBeFalse();

        $publish(2)->assertJsonPath('data.is_published_by_seller', true);

        expect($isPublishedBySeller())->toBeTrue();
    });

    it('lets a suspended store read its page', function () {
        $store = Store::factory()->suspended()->create();

        showVendorPage($store)->assertOk();
    });

    it('answers 401 to a guest', function () {
        $this->getJson('/api/vendor/page')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('answers 403 to a user without a store', function () {
        $this->actingAs(User::factory()->create())->getJson('/api/vendor/page')
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    });
});

describe('US-PAGE-01 the goods of the builder', function () {
    it('sends the newest 200 active products and an older picked one', function () {
        $store = Store::factory()->sellable()->create();
        $ids = insertActiveProducts($store, 202);
        Product::factory()->for($store)->archived()->create();
        StorePage::factory()->for($store)->create([
            'draft_sections' => [pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$ids[0]]])],
        ]);

        $sent = array_column(showVendorPage($store)->assertOk()->json('data.goods.products'), 'id');

        expect($sent)->toBe([...array_reverse(array_slice($ids, 2)), $ids[0]]);
    });

    it('lists the used categories in the order of the category tree and leaves out inactive ones', function () {
        $store = Store::factory()->sellable()->create();
        $secondRoot = Category::factory()->create(['sort_order' => 2]);
        $firstRoot = Category::factory()->create(['sort_order' => 1]);
        $closedRoot = Category::factory()->inactive()->create(['sort_order' => 3]);
        $inSecond = Category::factory()->create(['parent_id' => $secondRoot->id]);
        $later = Category::factory()->create(['parent_id' => $firstRoot->id, 'sort_order' => 2]);
        $earlier = Category::factory()->create(['parent_id' => $firstRoot->id, 'sort_order' => 1]);
        $inactive = Category::factory()->inactive()->create(['parent_id' => $firstRoot->id, 'sort_order' => 3]);
        $underClosed = Category::factory()->create(['parent_id' => $closedRoot->id]);
        $empty = Category::factory()->create(['parent_id' => $firstRoot->id, 'sort_order' => 4]);
        $listed = fn (Category $category) => Product::factory()->for($store)->active()->create(['category_id' => $category->id])->id;
        $secondProduct = $listed($inSecond);
        $laterProducts = [$listed($later), $listed($later)];
        $earlierProduct = $listed($earlier);
        $listed($inactive);
        $listed($underClosed);
        StorePage::factory()->for($store)->create([
            'draft_sections' => [pageSection('categories_grid', [
                'category_ids' => [$underClosed->id, $empty->id, $later->id, $inactive->id, 999999],
            ])],
        ]);

        $goods = showVendorPage($store)->assertOk()->json('data.goods');

        expect(array_column($goods['categories'], 'product_ids', 'id'))->toBe([
            $earlier->id => [$earlierProduct],
            $later->id => array_reverse($laterProducts),
            $inSecond->id => [$secondProduct],
        ])
            ->and(array_column($goods['unused_categories'], 'id'))->toBe([$inactive->id, $empty->id, $underClosed->id])
            ->and(array_keys($goods['unused_categories'][0]))->toBe(['id', 'slug', 'name', 'name_ar']);
    });

    it('names the picked products of the draft and the published page that shoppers cannot see', function () {
        $store = Store::factory()->sellable()->create();
        $archived = Product::factory()->for($store)->archived()->create(['name' => 'Old teapot']);
        $unfinished = Product::factory()->for($store)->create(['name' => 'New bowl']);
        ProductImage::factory()->for($archived)->create(['width' => 900, 'height' => 900, 'alt_text' => null]);
        StorePage::factory()->for($store)->create([
            'draft_sections' => [pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$archived->id, 999999]])],
            'published_sections' => [pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$unfinished->id]])],
        ]);

        $goods = showVendorPage($store)->assertOk()->json('data.goods');

        expect(array_map(fn (array $product) => Arr::except($product, 'image'), $goods['hidden_products']))->toBe([
            ['id' => $unfinished->id, 'name' => 'New bowl', 'status' => 'draft'],
            ['id' => $archived->id, 'name' => 'Old teapot', 'status' => 'archived'],
        ])
            ->and($goods['hidden_products'][0]['image'])->toBeNull()
            ->and(array_keys($goods['hidden_products'][1]['image']))->toBe(['urls', 'width', 'height', 'alt_text'])
            ->and($goods['products'])->toBe([]);
    });

    it('sends the photos of listed products first and then the used photos of hidden ones, with their names', function () {
        $store = Store::factory()->sellable()->create();
        $archived = Product::factory()->for($store)->archived()->create(['name' => 'Old teapot']);
        $active = Product::factory()->for($store)->active()->create();
        $used = ProductImage::factory()->for($archived)->create();
        ProductImage::factory()->for($archived)->create(['sort_order' => 1]);
        $second = ProductImage::factory()->for($active)->create(['sort_order' => 1]);
        $first = ProductImage::factory()->for($active)->create(['sort_order' => 0]);
        StorePage::factory()->for($store)->create([
            'draft_sections' => [pageSection('text_image', ['body' => 'Fired here.', 'image_key' => $used->object_key])],
        ]);

        $photos = showVendorPage($store)->assertOk()->json('data.goods.photos');

        expect(array_column($photos, 'image_key'))->toBe([$first->object_key, $second->object_key, $used->object_key])
            ->and($photos[2]['product_name'])->toBe('Old teapot');
    });

    it('never sends another store\'s product or photo that a stored page names', function () {
        $store = Store::factory()->sellable()->create();
        $otherStore = Store::factory()->sellable()->create();
        $active = Product::factory()->for($otherStore)->active()->create();
        $archived = Product::factory()->for($otherStore)->archived()->create();
        $image = ProductImage::factory()->for($archived)->create();
        StorePage::factory()->for($store)->published([
            pageSection('featured_products', ['heading' => 'Favourites', 'product_ids' => [$active->id, $archived->id]]),
            pageSection('hero', ['heading' => 'Acme', 'subheading' => 'Cups', 'image_key' => $image->object_key]),
        ])->create();

        $goods = showVendorPage($store)->assertOk()->json('data.goods');

        expect($goods['products'])->toBe([])
            ->and($goods['photos'])->toBe([])
            ->and($goods['hidden_products'])->toBe([]);
    });
});
