<?php

use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;

/**
 * Attaches one in-stock variant so the product renders a price in its ProductCard.
 */
function searchTestWithVariant(Product $product): Product
{
    ProductVariant::factory()->for($product)->withStock(3)->create();

    return $product;
}

/**
 * Creates active products of the store with these names and returns their ids.
 *
 * @param  list<string>  $names
 * @return list<int>
 */
function searchTestProducts(Store $store, array $names): array
{
    return array_map(
        fn (string $name): int => Product::factory()->for($store)->active()->create(['name' => $name])->id,
        $names,
    );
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

describe('FR-I18N-5 search text normalization', function () {
    it('finds either spelling with either spelling', function (string $first, string $second) {
        $ids = searchTestProducts(Store::factory()->sellable()->create(), [$first, $second]);

        foreach ([$first, $second] as $term) {
            $this->getJson('/api/search?q='.urlencode($term))->assertOk()
                ->assertJsonPath('data.*.id', $ids);
        }
    })->with([
        'alef with hamza above' => ['أحمر', 'احمر'],
        'alef with hamza below' => ['إبريق', 'ابريق'],
        'alef with madda' => ['آنية', 'انية'],
        'alef wasla' => ['ٱلقمر', 'القمر'],
        'ta marbuta and ha' => ['قهوة', 'قهوه'],
        'alef maqsura and ya' => ['مستشفى', 'مستشفي'],
        'diacritics U+064B to U+0652' => ["ك\u{064B}ت\u{064C}ا\u{064D}ب\u{064E} ج\u{064F}د\u{0650}ي\u{0651}د\u{0652}", 'كتاب جديد'],
        'superscript alef U+0670' => ["ه\u{0670}ذا", 'هذا'],
        'tatweel' => ['قـــهوة', 'قهوة'],
        'letter case' => ['Coffee Mug', 'cOFFEE mUG'],
    ]);

    it('orders by the closeness of the normalized texts', function () {
        [$longer, $exact] = searchTestProducts(Store::factory()->sellable()->create(), ['احمر داكن جدا', 'أَحْمَر']);

        $this->getJson('/api/search?q='.urlencode('احمر'))->assertOk()
            ->assertJsonPath('data.*.id', [$exact, $longer]);
    });

    it('matches %, _ and \\ as written when the term also holds characters that are removed', function (string $term, string $name) {
        searchTestProducts(Store::factory()->sellable()->create(), ['100 Wool', '100% Wool', 'Abc Mug', 'a_c Mug', 'Back Slash', 'Back\\Slash']);

        $this->getJson('/api/search?q='.urlencode($term))->assertOk()
            ->assertJsonPath('data.*.name', [$name]);
    })->with([
        'percent' => ['0ـ%', '100% Wool'],
        'underscore' => ["a\u{064E}_c", 'a_c Mug'],
        'backslash' => ['kـ\\S', 'Back\\Slash'],
    ]);

    it('finds nothing when fewer than 2 characters are left', function (string $term) {
        $store = Store::factory()->sellable()->create();
        searchTestProducts($store, ['باب', 'Mug']);

        $this->getJson('/api/search?q='.urlencode($term))->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 0)
            ->assertJsonPath('meta.all_total', 0)
            ->assertJsonPath('meta.open_stores', 1)
            ->assertJsonPath('meta.stores', []);
    })->with([
        'diacritics only' => ["\u{064B}\u{064C}"],
        'tatweel only' => ['ـــ'],
        'one letter and a diacritic' => ["ب\u{064E}"],
    ]);
});

describe('US-DISC-01 search sort', function () {
    it('pages the matches in the order of the card price, those without one last, ties by id', function (string $sort, array $names, array $prices) {
        $store = Store::factory()->sellable()->create(['slug' => 'acme']);
        $listed = function (string $name, array ...$variants) use ($store): void {
            $product = Product::factory()->for($store)->active()->create(['name' => $name]);

            foreach ($variants as $position => $variant) {
                ProductVariant::factory()->for($product)->create([
                    'attributes' => ['Size' => "S{$position}"],
                    'options_signature' => "size:s{$position}",
                    'position' => $position,
                    ...$variant,
                ]);
            }
        };
        // The first of each tie has the longer name, so an order by closeness would put it second.
        $listed('Mug with a long name', ['price_cents' => 300], ['price_cents' => 50, 'status' => VariantStatus::Archived]);
        $listed('Mug two prices', ['price_cents' => 900], ['price_cents' => 100]);
        $listed('Mug with only an archived option', ['price_cents' => 10, 'status' => VariantStatus::Archived]);
        $listed('Mug without options');
        $listed('Mug', ['price_cents' => 300]);
        foreach (range(10, 27) as $number) {
            $listed("Mug {$number}", ['price_cents' => $number * 100]);
        }

        $first = $this->getJson("/api/search?q=mug&store=acme&sort={$sort}")->assertOk();
        $second = $this->getJson($first->json('links.next'))->assertOk()->assertJsonPath('links.next', null);
        $cards = collect([...$first->json('data'), ...$second->json('data')]);

        expect($first->json('links.next'))->toContain("sort={$sort}")->toContain('store=acme')
            ->and($cards->pluck('name')->all())->toBe($names)
            ->and($cards->pluck('price_from_cents')->all())->toBe($prices);
    })->with([
        'cheapest first' => [
            'price_asc',
            ['Mug two prices', 'Mug with a long name', 'Mug', ...array_map(fn (int $number): string => "Mug {$number}", range(10, 27)), 'Mug with only an archived option', 'Mug without options'],
            [100, 300, 300, ...range(1000, 2700, 100), null, null],
        ],
        'dearest first' => [
            'price_desc',
            [...array_map(fn (int $number): string => "Mug {$number}", range(27, 10)), 'Mug with a long name', 'Mug', 'Mug two prices', 'Mug with only an archived option', 'Mug without options'],
            [...range(2700, 1000, 100), 300, 300, 100, null, null],
        ],
    ]);
});

describe('US-DISC-01 search stores and counts', function () {
    beforeEach(function () {
        $open = fn (string $name, string $slug, array $attributes = []): Store => Store::factory()->sellable()
            ->create(['name' => $name, 'slug' => $slug, ...$attributes]);
        $mugs = fn (int $count): array => array_map(fn (int $number): string => "Mug {$number}", range(1, $count));

        $acme = $open('Acme', 'acme');
        searchTestProducts($acme, $mugs(4));
        Product::factory()->for($acme)->create(['name' => 'Mug draft']);
        Product::factory()->for($acme)->archived()->create(['name' => 'Mug archived']);
        searchTestProducts($open('Twin', 'twin-b'), $mugs(2));
        searchTestProducts($open('Twin', 'twin-a'), $mugs(2));
        searchTestProducts($open('Zed', 'zed', ['theme' => ['primary_color' => '#112233']]), $mugs(15));
        searchTestProducts($open('Dune', 'dune'), ['Teapot']);
        searchTestProducts(Store::factory()->suspended()->create(['slug' => 'shut']), $mugs(3));
        searchTestProducts(Store::factory()->sellable()->sandbox()->create(['slug' => 'copy']), $mugs(3));
    });

    it('counts every match per store, whatever store and page are asked', function (string $query, int $total) {
        $response = $this->getJson("/api/search?q=mug{$query}")->assertOk()
            ->assertJsonPath('meta.total', $total)
            ->assertJsonPath('meta.all_total', 23)
            ->assertJsonPath('meta.open_stores', 5);

        expect($response->json('meta.stores'))->toBe([
            ['slug' => 'zed', 'name' => 'Zed', 'theme' => ['primary_color' => '#112233'], 'matches' => 15],
            ['slug' => 'acme', 'name' => 'Acme', 'theme' => [], 'matches' => 4],
            ['slug' => 'twin-a', 'name' => 'Twin', 'theme' => [], 'matches' => 2],
            ['slug' => 'twin-b', 'name' => 'Twin', 'theme' => [], 'matches' => 2],
        ])->and($response->getContent())->toContain('"name":"Acme","theme":{},"matches":4');
    })->with([
        'every store' => ['', 23],
        'the second page' => ['&page=2', 23],
        'one store' => ['&store=acme', 4],
        'a store without a match' => ['&store=dune', 0],
        'a suspended store' => ['&store=shut', 0],
        'a sandbox store' => ['&store=copy', 0],
        'an unknown store' => ['&store=nowhere', 0],
        'empty store and sort' => ['&store=&sort=', 23],
    ]);

    it('lists only the chosen store\'s matches', function () {
        $response = $this->getJson('/api/search?q=mug&store=acme')->assertOk();

        expect($response->json('data.*.store.slug'))->toBe(array_fill(0, 4, 'acme'));
    });
});

describe('US-DISC-01 search parameters and queries', function () {
    it('returns 422 on a badly written store or sort', function (string $query, string $field) {
        $this->getJson("/api/search?q=mug&{$query}")
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);
    })->with([
        'store with capitals' => ['store=Acme', 'store'],
        'store with a space' => ['store=acme%20goods', 'store'],
        'store as a list' => ['store[]=acme', 'store'],
        'unknown sort' => ['sort=price', 'sort'],
    ]);

    it('runs as many queries for 7 stores as for 1', function (string $query) {
        $addStore = function (): void {
            $store = Store::factory()->sellable()->create();

            foreach (searchTestProducts($store, ['Mug one', 'Mug two']) as $productId) {
                ProductVariant::factory()->for(Product::findOrFail($productId))->create();
                ProductImage::factory()->for(Product::findOrFail($productId))->create();
            }
        };
        $countQueries = function () use ($query): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson("/api/search?q=mug{$query}")->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $addStore();
        $forOne = $countQueries();

        foreach (range(1, 6) as $ignored) {
            $addStore();
        }

        expect($countQueries())->toBe($forOne);
    })->with([
        'closest first' => [''],
        'by price' => ['&sort=price_asc'],
    ]);
});
