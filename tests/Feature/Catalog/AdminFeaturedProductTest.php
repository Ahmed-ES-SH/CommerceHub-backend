<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

function readFeaturedLists(?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson('/api/admin/featured');
}

function searchAsAdmin(string $query, ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson('/api/admin/products'.$query);
}

function featuredOptionOf(Product $product, string $size, int $priceCents): ProductVariant
{
    return ProductVariant::factory()->for($product)->create([
        'attributes' => ['Size' => $size],
        'options_signature' => "size:{$size}",
        'price_cents' => $priceCents,
    ]);
}

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

describe('US11 US-FEAT-01 the admin\'s featured lists', function () {
    it('answers a product with its lowest price, its stock, its category, its first photo and its store', function () {
        $this->travelTo('2026-12-07 09:14:03');
        $store = Store::factory()->sellable()->create(['name' => 'Copper Kettle', 'slug' => 'copper-kettle', 'theme' => ['primary_color' => '#a1522a']]);
        $category = Category::factory()->subcategory()->create(['name' => 'Kitchen', 'name_ar' => 'المطبخ', 'slug' => 'kitchen']);
        $product = Product::factory()->for($store)->for($category)->active()->nominated()
            ->create(['name' => 'Pour-over set', 'description' => 'Glazed by hand.']);
        ProductVariant::factory()->for($product)->withStock(10)->withReserved(3)
            ->create(['attributes' => ['Size' => 'L'], 'options_signature' => 'size:l', 'price_cents' => 5200]);
        ProductVariant::factory()->for($product)->withStock(10)
            ->create(['attributes' => ['Size' => 'S'], 'options_signature' => 'size:s', 'price_cents' => 4200]);
        ProductVariant::factory()->for($product)->withStock(50)->archived()
            ->create(['attributes' => ['Size' => 'XS'], 'options_signature' => 'size:xs', 'price_cents' => 100]);
        ProductImage::factory()->for($product)->create(['sort_order' => 1, 'alt_text' => 'Side view']);
        $firstPhoto = ProductImage::factory()->for($product)->create(['sort_order' => 0, 'alt_text' => 'Front view']);

        $item = readFeaturedLists()->assertOk()->json('data.nominated.0');

        expect(Arr::except($item, 'image'))->toBe([
            'id' => $product->id,
            'name' => 'Pour-over set',
            'description' => 'Glazed by hand.',
            'status' => 'active',
            'featured_status' => 'nominated',
            'featured_nominated_at' => '2026-12-07T09:14:03+00:00',
            'featured_at' => null,
            'price_from_cents' => 4200,
            'has_price_range' => true,
            'available' => 17,
            'category' => ['id' => $category->id, 'slug' => 'kitchen', 'name' => 'Kitchen', 'name_ar' => 'المطبخ'],
            'store' => [
                'id' => $store->id,
                'slug' => 'copper-kettle',
                'name' => 'Copper Kettle',
                'theme' => ['primary_color' => '#a1522a'],
                'logo' => null,
                'initials' => 'CK',
                'status' => 'active',
            ],
        ])
            ->and($item['image']['alt_text'])->toBe('Front view')
            ->and($item['image']['urls']['800'])->toContain("{$firstPhoto->object_key}_800.webp");
    });

    it('keeps a featured product that is off sale, with no price or stock when no option is active', function () {
        $product = Product::factory()->for(Store::factory()->sellable())->archived()->featured()->create(['description' => null]);
        ProductVariant::factory()->for($product)->withStock(5)->archived()->create();

        $response = readFeaturedLists()->assertOk();

        expect(Arr::only($response->json('data.featured.0'), ['id', 'description', 'status', 'price_from_cents', 'has_price_range', 'available', 'image']))
            ->toBe(['id' => $product->id, 'description' => null, 'status' => 'archived', 'price_from_cents' => null, 'has_price_range' => false, 'available' => 0, 'image' => null]);
    });

    it('shows no price range when every active option costs the same', function () {
        $product = Product::factory()->for(Store::factory()->sellable())->active()->nominated()->create();
        featuredOptionOf($product, 's', 4200);
        featuredOptionOf($product, 'l', 4200);

        readFeaturedLists()->assertOk()->assertJsonPath('data.nominated.0.has_price_range', false);
    });

    it('answers empty lists and a zero total when nothing was requested or featured', function () {
        Product::factory()->for(Store::factory()->sellable())->active()->create();

        readFeaturedLists()->assertOk()->assertExactJson([
            'data' => ['nominated' => [], 'featured' => []],
            'meta' => ['nominated_total' => 0],
        ]);
    });

    it('holds a request out of the queue and its total while its product is off sale', function () {
        $store = Store::factory()->sellable()->create();
        $suspendedStore = Store::factory()->suspended()->create();
        $draft = Product::factory()->for($store)->nominated()->create(['featured_nominated_at' => now()->subDays(4)]);
        $archived = Product::factory()->for($store)->archived()->nominated()->create(['featured_nominated_at' => now()->subDays(3)]);
        $suspended = Product::factory()->for($suspendedStore)->active()->nominated()->create(['featured_nominated_at' => now()->subDays(2)]);
        $onSale = Product::factory()->for($store)->active()->nominated()->create(['featured_nominated_at' => now()->subDay()]);
        $admin = User::factory()->platformAdmin()->create();

        readFeaturedLists($admin)->assertOk()
            ->assertJsonPath('data.nominated.*.id', [$onSale->id])
            ->assertJsonPath('meta.nominated_total', 1);

        $draft->update(['status' => 'active']);
        $archived->update(['status' => 'active', 'archived_at' => null]);
        app(ChangeStoreStatus::class)->handle($suspendedStore, StoreStatus::Active, StoreActorType::System);

        readFeaturedLists($admin)->assertOk()
            ->assertJsonPath('data.nominated.*.id', [$draft->id, $archived->id, $suspended->id, $onSale->id])
            ->assertJsonPath('meta.nominated_total', 4);
    });

    it('lists the 20 oldest requests, ties by id, and counts them all', function () {
        $this->freezeSecond();
        $requests = Product::factory()->for(Store::factory()->sellable())->active()->nominated();
        $newest = $requests->create();
        $tiedFirst = $requests->create(['featured_nominated_at' => now()->subHour()]);
        $tiedSecond = $requests->create(['featured_nominated_at' => now()->subHour()]);
        $older = [];
        foreach (range(1, 19) as $daysAgo) {
            $older[] = $requests->create(['featured_nominated_at' => now()->subDays($daysAgo)])->id;
        }
        // An updated row is stored after the others, so the database's own order isn't the id order.
        Product::query()->whereKey($tiedFirst->id)->update(['name' => 'Rewritten']);

        readFeaturedLists()->assertOk()
            ->assertJsonPath('data.nominated.*.id', [...array_reverse($older), $tiedFirst->id])
            ->assertJsonPath('meta.nominated_total', 22);
    });

    it('orders the featured list as the home page does, also between products featured in the same second', function () {
        $store = Store::factory()->sellable()->create();
        $factory = Product::factory()->for($store)->active();
        $newer = [];
        foreach (range(1, 11) as $minutesAgo) {
            $newer[] = $factory->featured(now()->subMinutes($minutesAgo))->create()->id;
        }
        $sameSecond = now()->subHour();
        [$thirteenth, $twelfth] = $factory->featured($sameSecond)->count(2)->create()->pluck('id')->all();

        readFeaturedLists()->assertOk()->assertJsonPath('data.featured.*.id', [...$newer, $twelfth, $thirteenth]);
        $this->getJson('/api/home')->assertOk()->assertJsonPath('data.featured.*.id', [...$newer, $twelfth]);
    });
});

describe('US11 US-FEAT-01 the admin\'s product search', function () {
    it('finds the products on sale by name, the closest first, whatever their featured status', function () {
        $store = Store::factory()->sellable()->create();
        $factory = Product::factory()->for($store)->active();
        $factory->nominated()->create(['name' => 'Enormous Enamel Camping Mug']);
        $factory->featured()->create(['name' => 'Mug Rack']);
        $factory->create(['name' => 'Mug']);
        $factory->create(['name' => 'Teapot']);
        Product::factory()->for($store)->create(['name' => 'Mug Draft']);
        Product::factory()->for(Store::factory()->suspended())->active()->create(['name' => 'Mug Suspended']);

        searchAsAdmin('?q=mug')->assertOk()
            ->assertJsonPath('data.*.name', ['Mug', 'Mug Rack', 'Enormous Enamel Camping Mug'])
            ->assertJsonPath('meta.total', 3);
    });

    it('matches %, _ and \\ as written', function (string $term, string $name) {
        $factory = Product::factory()->for(Store::factory()->sellable())->active();
        foreach (['Abc Mug', 'a_c Mug', '100 Wool', '100% Wool', 'Back Slash', 'Back\\Slash'] as $productName) {
            $factory->create(['name' => $productName]);
        }

        searchAsAdmin('?q='.urlencode($term))->assertOk()->assertJsonPath('data.*.name', [$name]);
    })->with([
        'underscore' => ['a_c', 'a_c Mug'],
        'percent' => ['0%', '100% Wool'],
        'backslash' => ['k\\S', 'Back\\Slash'],
    ]);

    it('finds an Arabic name in another spelling', function () {
        $product = Product::factory()->for(Store::factory()->sellable())->active()->create(['name' => 'قَهْوَة']);

        searchAsAdmin('?q='.urlencode('قهوه'))->assertOk()->assertJsonPath('data.*.id', [$product->id]);
    });

    it('finds nothing when fewer than 2 characters of the term are left', function () {
        Product::factory()->for(Store::factory()->sellable())->active()->create(['name' => 'Mug']);

        searchAsAdmin('?q='.urlencode("\u{064B}\u{064C}"))->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0);
    });

    it('pages the matches and counts all of them', function (int $page, int $onThePage) {
        Product::factory()->for(Store::factory()->sellable())->active()->count(3)
            ->sequence(fn ($sequence): array => ['name' => "Mug {$sequence->index}"])
            ->create();

        searchAsAdmin("?q=mug&per_page=2&page={$page}")->assertOk()
            ->assertJsonCount($onThePage, 'data')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonPath('meta.current_page', $page);
    })->with([
        'the last page' => [2, 1],
        'past the last page' => [3, 0],
    ]);

    it('keeps the search in the page links', function () {
        Product::factory()->for(Store::factory()->sellable())->active()->count(2)
            ->sequence(fn ($sequence): array => ['name' => "Mug {$sequence->index}"])
            ->create();

        $nextPage = searchAsAdmin('?q=mug&per_page=1')->assertOk()->json('links.next');

        expect($nextPage)->toContain('q=mug')->toContain('per_page=1')->toContain('page=2');
    });

    it('accepts the limits of each parameter and counts an empty one as not sent', function (string $query, int $perPage) {
        searchAsAdmin($query)->assertOk()->assertJsonPath('meta.per_page', $perPage);
    })->with([
        'empty page and per_page' => ['?q=mug&page=&per_page=', 20],
        'two characters once trimmed' => ['?q=%20%20mu%20%20', 20],
        '100 characters once trimmed' => ['?q=%20'.str_repeat('m', 100).'%20', 20],
        'per_page 1' => ['?q=mug&per_page=1', 1],
        'per_page 50' => ['?q=mug&per_page=50', 50],
    ]);

    it('returns 422 on the parameter that is out of bounds', function (string $query, string $field) {
        searchAsAdmin($query)->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'no q' => ['', 'q'],
        'a blank q' => ['?q=%20%20', 'q'],
        'one character once trimmed' => ['?q=%20m%20', 'q'],
        '101 characters' => ['?q='.str_repeat('m', 101), 'q'],
        'page 0' => ['?q=mug&page=0', 'page'],
        'per_page 0' => ['?q=mug&per_page=0', 'per_page'],
        'per_page 51' => ['?q=mug&per_page=51', 'per_page'],
    ]);
});

describe('US11 the admin\'s featured endpoints', function () {
    it('runs the same number of queries for one product as for three', function (string $path) {
        $admin = User::factory()->platformAdmin()->create();
        $addProducts = function (): void {
            foreach (['nominated', 'featured'] as $state) {
                $product = Product::factory()->for(Store::factory()->sellable())->active()->{$state}()->create(['name' => 'Mug']);
                ProductVariant::factory()->for($product)->create();
                ProductImage::factory()->for($product)->create();
            }
        };
        $queriesToRead = function () use ($admin, $path): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->getJson($path)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $addProducts();
        $forOne = $queriesToRead();

        $addProducts();
        $addProducts();

        expect($queriesToRead())->toBe($forOne);
    })->with([
        'the lists' => '/api/admin/featured',
        'the search' => '/api/admin/products?q=mug',
    ]);

    it('returns 401 to a guest', function (string $method, string $path) {
        $product = Product::factory()->for(Store::factory()->sellable())->active()->create();

        $this->json($method, str_replace('{id}', (string) $product->id, $path), ['decision' => 'feature'])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        expect(featuredColumns($product)['status'])->toBe('none');
    })->with('admin featured routes');

    it('returns 403 to anyone who is not a platform admin', function (string $method, string $path, Closure $signIn) {
        $product = Product::factory()->for(Store::factory()->sellable())->active()->create();

        $this->actingAs($signIn())->json($method, str_replace('{id}', (string) $product->id, $path), ['decision' => 'feature'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');

        expect(featuredColumns($product)['status'])->toBe('none');
    })->with('admin featured routes')->with([
        'a customer' => [fn () => User::factory()->create()],
        'a seller' => [fn () => Store::factory()->sellable()->create()->owner],
    ]);

    it('lets the demo admin read the lists and the search', function (string $path, string $idPath) {
        $product = Product::factory()->for(Store::factory()->sellable())->active()->nominated()->create(['name' => 'Mug']);

        $this->actingAs(User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->getJson($path)
            ->assertOk()
            ->assertJsonPath($idPath, $product->id);
    })->with([
        'the lists' => ['/api/admin/featured', 'data.nominated.0.id'],
        'the search' => ['/api/admin/products?q=mug', 'data.0.id'],
    ]);

    it('returns 403 DEMO_READ_ONLY to the demo admin who decides, and changes nothing', function () {
        $product = Product::factory()->for(Store::factory()->sellable())->active()->create();

        $this->actingAs(User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->postJson("/api/admin/products/{$product->id}/featured", ['decision' => 'feature'])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect(featuredColumns($product)['status'])->toBe('none');
    });
});

dataset('admin featured routes', [
    'the lists' => ['get', '/api/admin/featured'],
    'the search' => ['get', '/api/admin/products?q=mug'],
    'a decision' => ['post', '/api/admin/products/{id}/featured'],
]);
