<?php

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Database\Seeders\CatalogueSeeder;
use Database\Seeders\CategorySeeder;
use Database\Seeders\SampleStorePage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

beforeEach(function () {
    Queue::fake([RevalidateStorefront::class]);
});

function seedSampleCatalogue(): void
{
    test()->seed([CategorySeeder::class, CatalogueSeeder::class]);
}

function samplePage(string $storeSlug): StorePage
{
    return StorePage::query()->whereRelation('store', 'slug', $storeSlug)->sole();
}

/** Puts back the page that every sample store had before it got one of its own. */
function putBackDefaultPage(string $storeSlug): StorePage
{
    $page = samplePage($storeSlug);
    $sections = [
        [
            'id' => (string) Str::uuid(),
            'type' => 'hero',
            'props' => ['heading' => $page->store->name, 'subheading' => $page->store->description],
        ],
        [
            'id' => (string) Str::uuid(),
            'type' => 'product_grid',
            'props' => ['heading' => 'All products', 'show_filter' => true],
        ],
    ];
    $page->update(['draft_sections' => $sections, 'published_sections' => $sections, 'draft_version' => 1]);

    return $page->fresh();
}

describe('CatalogueSeeder', function () {
    it('creates every sample store with its status, theme and vendor owner', function () {
        seedSampleCatalogue();

        $stores = Store::query()->with('owner')->get()->keyBy('slug');

        expect($stores->keys()->sort()->values()->all())->toBe([
            'byte-bazaar',
            'copper-kettle',
            'moss-and-mortar',
            'northwind-knits',
            'paper-and-pine',
            'rusty-spoke',
            'salt-lane-tea',
        ]);

        foreach ([
            'northwind-knits' => StoreStatus::Active,
            'salt-lane-tea' => StoreStatus::Active,
            'copper-kettle' => StoreStatus::Active,
            'paper-and-pine' => StoreStatus::Active,
            'byte-bazaar' => StoreStatus::Active,
            'moss-and-mortar' => StoreStatus::Active,
            'rusty-spoke' => StoreStatus::Suspended,
        ] as $slug => $status) {
            expect($stores[$slug]->status)->toBe($status)
                ->and($stores[$slug]->owner->email)->toBe("{$slug}@seed.commercehub.test")
                ->and($stores[$slug]->owner->is_demo)->toBeTrue();
        }

        $copperKettle = require base_path('database/seeders/data/catalogue/copper-kettle.php');

        expect($stores['copper-kettle']->theme)->toEqual($copperKettle['theme']);
    });

    it('creates products with categories and variants with stock', function () {
        seedSampleCatalogue();

        $product = Product::query()->where('slug', 'merino-hoodie')->with(['category', 'variants'])->sole();

        expect($product->status)->toBe(ProductStatus::Active)
            ->and($product->featured_status->value)->toBe('approved')
            ->and($product->featured_at)->not->toBeNull()
            ->and($product->category->slug)->toBe('knitwear')
            ->and($product->variants)->toHaveCount(12);

        $variant = $product->variants->firstWhere('sku', 'NWK-101-1');

        expect($variant)->not->toBeNull()
            ->and($variant->attributes)->toEqual(['Color' => 'Oat', 'Size' => 'S'])
            ->and($variant->options_signature)->toBe('color:oat|size:s')
            ->and($variant->price_cents)->toBe(6400)
            ->and($variant->compare_at_price_cents)->toBe(7800)
            ->and($variant->position)->toBe(0)
            ->and($variant->on_hand)->toBe(4)
            ->and($variant->reserved)->toBe(0);

        expect(InventoryMovement::query()->where('variant_id', $variant->id)->sole())
            ->type->value->toBe('adjustment')
            ->on_hand_delta->toBe(4)
            ->note->toBe('Initial stock');

        expect(Product::query()->whereDoesntHave('variants')->exists())->toBeFalse()
            ->and(Product::query()->whereDoesntHave('category')->exists())->toBeFalse();
    });

    it('lists an active store products through the public endpoint', function () {
        seedSampleCatalogue();

        $copperKettle = require base_path('database/seeders/data/catalogue/copper-kettle.php');

        $response = $this->getJson('/api/stores/copper-kettle/products')->assertOk();

        expect($response->json('meta.total'))->toBe(count($copperKettle['products']))
            ->and(collect($response->json('data'))->pluck('slug'))->toContain('speckled-stoneware-mug')
            ->and($response->json('data.0.store.theme.primary_color'))->toBe($copperKettle['theme']['primary_color']);

        $this->getJson('/api/stores/rusty-spoke/products')
            ->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE');
    });

    it('adds nothing on a second run', function () {
        seedSampleCatalogue();

        $counts = [
            'users' => User::query()->count(),
            'stores' => Store::query()->count(),
            'products' => Product::query()->count(),
            'variants' => ProductVariant::query()->count(),
            'movements' => InventoryMovement::query()->count(),
        ];

        foreach ($counts as $count) {
            expect($count)->toBeGreaterThan(0);
        }

        $pages = StorePage::query()->orderBy('id')->get()->toArray();
        $updatedAt = Product::query()->where('slug', 'merino-hoodie')->value('updated_at');
        $ownersUpdatedAt = User::query()->orderBy('id')->pluck('updated_at', 'id')->all();

        $this->travel(1)->minutes();
        $this->seed(CatalogueSeeder::class);

        expect([
            'users' => User::query()->count(),
            'stores' => Store::query()->count(),
            'products' => Product::query()->count(),
            'variants' => ProductVariant::query()->count(),
            'movements' => InventoryMovement::query()->count(),
        ])->toBe($counts)
            ->and(Product::query()->where('slug', 'merino-hoodie')->value('updated_at'))->toEqual($updatedAt)
            ->and(User::query()->orderBy('id')->pluck('updated_at', 'id')->all())->toEqual($ownersUpdatedAt)
            ->and(StorePage::query()->orderBy('id')->get()->toArray())->toBe($pages);
    });

    it('marks an owner from an earlier run as a sample person and keeps the name and password', function () {
        seedSampleCatalogue();
        $owner = User::query()->where('email', 'northwind-knits@seed.commercehub.test')->sole();
        $owner->forceFill(['is_demo' => false, 'name' => 'Renamed owner'])->save();
        $password = $owner->password;

        $this->seed(CatalogueSeeder::class);

        expect($owner->fresh())
            ->is_demo->toBeTrue()
            ->name->toBe('Renamed owner')
            ->password->toBe($password);
    });

    it('leaves an existing store and product untouched', function () {
        $this->seed(CategorySeeder::class);

        $owner = User::factory()->create();
        $store = Store::factory()->active()->create([
            'owner_id' => $owner->id,
            'name' => 'Demo Store',
            'slug' => 'demo-store',
            'description' => 'Mine',
            'theme' => ['primary_color' => '#123456'],
        ]);
        $product = Product::factory()->for($store)->active()->create([
            'name' => 'My product',
            'slug' => 'my-product',
            'description' => 'Keep me',
        ]);

        $this->seed(CatalogueSeeder::class);

        expect($store->fresh())
            ->name->toBe('Demo Store')
            ->description->toBe('Mine')
            ->theme->toBe(['primary_color' => '#123456'])
            ->and($product->fresh())
            ->name->toBe('My product')
            ->description->toBe('Keep me')
            ->status->toBe(ProductStatus::Active)
            ->and($owner->fresh()->is_demo)->toBeFalse();

        expect(Store::query()->count())->toBe(8)
            ->and(Product::query()->count())->toBe(74);
    });

    it('gives an open sample store its own page in stored form', function (string $slug, array $types, array $products, array $categories) {
        $this->freezeSecond();

        seedSampleCatalogue();

        $page = samplePage($slug);
        $sections = collect($page->published_sections);
        $sectionIds = $sections->pluck('id');

        expect($page->draft_sections)->toBe($page->published_sections)
            ->and($page->draft_version)->toBe(2)
            ->and($page->published_at)->toEqual(now())
            ->and($page->draft_saved_at)->toEqual(now())
            ->and($sections->pluck('type')->all())->toBe($types)
            ->and($sectionIds->unique()->filter(fn (string $id): bool => Str::isUuid($id)))->toHaveCount(count($types))
            ->and($sections->pluck('props.product_ids')->flatten()->filter()->values()->all())->toBe(array_map(
                fn (string $product): int => Product::query()->where(['store_id' => $page->store_id, 'slug' => $product])->sole()->id,
                $products,
            ))
            ->and($sections->pluck('props.category_ids')->flatten()->filter()->values()->all())->toBe(array_map(
                fn (string $category): int => Category::query()->whereNotNull('parent_id')->where('slug', $category)->sole()->id,
                $categories,
            ))
            ->and($sections->firstWhere('type', 'product_grid')['props']['show_filter'])->toBeTrue()
            ->and($sections->pluck('props')->dot()->filter(fn (mixed $value): bool => $value === null || $value === ''))->toBeEmpty();

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$page->store_id}");
    })->with([
        'northwind-knits' => [
            'northwind-knits',
            ['featured_products', 'product_grid', 'hero', 'text_image', 'newsletter_cta'],
            ['merino-hoodie', 'lambswool-scarf', 'ribbed-wool-beanie'],
            [],
        ],
        'salt-lane-tea' => [
            'salt-lane-tea',
            ['featured_products', 'product_grid', 'hero', 'text_image', 'newsletter_cta'],
            ['sencha-100-g-tin', 'jasmine-pearls', 'cast-iron-teapot'],
            [],
        ],
        'copper-kettle' => [
            'copper-kettle',
            ['categories_grid', 'product_grid', 'banner', 'hero', 'text_image', 'faq', 'newsletter_cta'],
            [],
            ['mugs-and-cups', 'bowls-and-plates', 'home-decor'],
        ],
        'paper-and-pine' => [
            'paper-and-pine',
            ['featured_products', 'product_grid', 'hero', 'text_image', 'newsletter_cta'],
            ['field-notebook-dot-grid', 'demonstrator-fountain-pen', 'cedar-pencils-set-of-6'],
            [],
        ],
        'byte-bazaar' => [
            'byte-bazaar',
            ['featured_products', 'product_grid', 'hero', 'newsletter_cta'],
            ['braided-usb-c-cable', 'gan-charger-65-w', 'compact-mechanical-keyboard'],
            [],
        ],
        'moss-and-mortar' => [
            'moss-and-mortar',
            ['featured_products', 'product_grid', 'hero', 'text_image', 'newsletter_cta'],
            ['pothos-in-a-clay-pot', 'snake-plant-30-cm', 'golden-barrel-cactus'],
            [],
        ],
    ]);

    it('leaves out the fields that a sample section does not have', function (string $slug, string $type, array $fields) {
        seedSampleCatalogue();

        $section = collect(samplePage($slug)->published_sections)->firstWhere('type', $type);

        expect(array_keys($section['props']))->toEqualCanonicalizing($fields);
    })->with([
        'featured products have no short text' => ['northwind-knits', 'featured_products', ['heading', 'product_ids']],
        'a grid without a short text' => ['northwind-knits', 'product_grid', ['heading', 'show_filter']],
        'a text section without a photo or its side' => ['copper-kettle', 'text_image', ['heading', 'body']],
    ]);

    it('keeps the default page on the suspended sample store', function () {
        seedSampleCatalogue();

        $page = samplePage('rusty-spoke');

        expect(array_column($page->published_sections, 'type'))->toBe(['hero', 'product_grid'])
            ->and($page->draft_version)->toBe(1);
    });

    it('upgrades a sample store that was seeded before it had a page of its own', function (Closure $makeEarlierState) {
        seedSampleCatalogue();
        $makeEarlierState();
        $this->travel(1)->minutes();
        $this->freezeSecond();
        Queue::fake([RevalidateStorefront::class]);

        $this->seed(CatalogueSeeder::class);

        $page = samplePage('copper-kettle');

        expect($page->published_sections[0]['type'])->toBe('categories_grid')
            ->and($page->draft_sections)->toBe($page->published_sections)
            ->and($page->draft_version)->toBe(2)
            ->and($page->published_at)->toEqual(now())
            ->and($page->draft_saved_at)->toEqual(now());

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$page->store_id}");
    })->with([
        'its page is still the default one' => [fn () => putBackDefaultPage('copper-kettle')],
        'it has no page row' => [fn () => samplePage('copper-kettle')->delete()],
    ]);

    it('keeps a sample page that its owner changed', function (string $changed) {
        seedSampleCatalogue();
        $page = putBackDefaultPage('copper-kettle');
        $sections = $page->{$changed};
        $sections[1]['props']['heading'] = 'Our own heading';
        $page->update([$changed => $sections]);
        $before = $page->fresh()->toArray();
        $this->travel(1)->minutes();
        Queue::fake([RevalidateStorefront::class]);

        $this->seed(CatalogueSeeder::class);

        expect($page->fresh()->toArray())->toBe($before);
        Queue::assertNotPushed(RevalidateStorefront::class);
    })->with([
        'only in the draft' => ['draft_sections'],
        'in the published page' => ['published_sections'],
    ]);

    it('stops at a page that picks something that does not exist', function (string $type, string $prop, string $kind) {
        $store = Store::factory()->active()->create();
        $data = [
            'name' => $store->name,
            'description' => $store->description,
            'page' => [['type' => $type, 'props' => ['heading' => 'Picks', $prop => ['no-such-thing']]]],
        ];

        expect(fn () => app(SampleStorePage::class)->seed($store, $data, collect()))
            ->toThrow(RuntimeException::class, "The {$kind} [no-such-thing] on the page of [{$store->slug}] does not exist.");

        $this->assertDatabaseMissing('store_pages', ['store_id' => $store->id]);
    })->with([
        'a product' => ['featured_products', 'product_slugs', 'product'],
        'a category' => ['categories_grid', 'category_slugs', 'category'],
    ]);
});
