<?php

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

function putDraft(Store $store, array $body): TestResponse
{
    return test()->actingAs(User::findOrFail($store->owner_id))->putJson('/api/vendor/page/draft', $body);
}

function saveDraft(Store $store, mixed $sections, mixed $versionSeen = 1): TestResponse
{
    return putDraft($store, ['draft_version_seen' => $versionSeen, 'sections' => $sections]);
}

function pageRowOf(Store $store): StorePage
{
    return StorePage::query()->where('store_id', $store->id)->sole();
}

/**
 * A section with every required field of its type.
 *
 * @param  array{product: int, category: int, photo: string}  $has
 * @return array{id: string, type: string, props: array<string, mixed>}
 */
function validSection(string $type, array $has): array
{
    return pageSection($type, match ($type) {
        'hero' => ['heading' => 'Acme', 'subheading' => 'Cups', 'cta_label' => 'Shop', 'cta_href' => '/s/acme'],
        'featured_products' => ['heading' => 'Favourites', 'product_ids' => [$has['product']]],
        'product_grid' => ['heading' => 'All products'],
        'categories_grid' => ['category_ids' => [$has['category']]],
        'banner' => ['text' => 'Sale', 'cta_label' => 'Shop', 'cta_href' => '/s/acme'],
        'text_image' => ['body' => 'Fired here.'],
        'faq' => ['items' => [['question' => 'Why?', 'answer' => 'Because.']]],
        'newsletter_cta' => ['heading' => 'News', 'body' => 'Monthly.', 'button_label' => 'Join'],
    });
}

beforeEach(function () {
    Queue::fake();

    $this->store = Store::factory()->sellable()->create();
    $category = Category::factory()->subcategory()->create();
    $product = Product::factory()->for($this->store)->active()->create(['category_id' => $category->id]);
    $this->has = [
        'product' => $product->id,
        'category' => $category->id,
        'photo' => ProductImage::factory()->for($product)->create()->object_key,
    ];
});

describe('US-PAGE-01 the stored form', function () {
    it('saves each section type trimmed, without blank and unknown props', function (string $type, Closure $props) {
        [$sent, $stored] = $props($this->has);
        $section = pageSection($type, $sent);
        $expected = [['id' => $section['id'], 'type' => $type, 'props' => $stored]];

        saveDraft($this->store, [[...$section, 'title' => 'dropped']])->assertOk()->assertJsonPath('data.draft_sections', $expected);

        expect(pageRowOf($this->store)->draft_sections)->toEqual($expected);
    })->with([
        'hero' => ['hero', fn (array $has) => [
            ['heading' => '  Acme  ', 'subheading' => 'Cups', 'cta_label' => 'Shop', 'cta_href' => ' /s/acme ', 'image_key' => $has['photo'], 'image_side' => 'left'],
            ['heading' => 'Acme', 'subheading' => 'Cups', 'cta_label' => 'Shop', 'cta_href' => '/s/acme', 'image_key' => $has['photo']],
        ]],
        'featured products, which have no short text' => ['featured_products', fn (array $has) => [
            ['heading' => 'Favourites', 'product_ids' => [$has['product']], 'lede' => 'Picked'],
            ['heading' => 'Favourites', 'product_ids' => [$has['product']]],
        ]],
        'product grid, filtered unless told otherwise' => ['product_grid', fn () => [
            ['heading' => 'All', 'lede' => '   '],
            ['heading' => 'All', 'show_filter' => true],
        ]],
        'product grid with the filter off' => ['product_grid', fn () => [
            ['heading' => 'All', 'lede' => 'Ours', 'show_filter' => false],
            ['heading' => 'All', 'lede' => 'Ours', 'show_filter' => false],
        ]],
        'categories' => ['categories_grid', fn (array $has) => [
            ['heading' => null, 'category_ids' => [$has['category']]],
            ['category_ids' => [$has['category']]],
        ]],
        'banner, with markup kept as plain text' => ['banner', fn () => [
            ['text' => '<b>Sale</b> &amp; <script>alert(1)</script>', 'cta_label' => '', 'cta_href' => null],
            ['text' => '<b>Sale</b> &amp; <script>alert(1)</script>'],
        ]],
        'text without a photo, whatever its side says' => ['text_image', fn () => [
            ['heading' => '', 'body' => "Fired\nhere.", 'image_side' => 'sideways'],
            ['body' => "Fired\nhere."],
        ]],
        'text with a photo' => ['text_image', fn (array $has) => [
            ['body' => 'Fired here.', 'image_key' => $has['photo'], 'image_side' => 'right'],
            ['body' => 'Fired here.', 'image_key' => $has['photo'], 'image_side' => 'right'],
        ]],
        'questions' => ['faq', fn () => [
            ['items' => [['question' => ' Why? ', 'answer' => 'Because.', 'open' => true]]],
            ['items' => [['question' => 'Why?', 'answer' => 'Because.']]],
        ]],
        'newsletter' => ['newsletter_cta', fn () => [
            ['heading' => 'News', 'body' => 'Monthly.', 'button_label' => 'Join'],
            ['heading' => 'News', 'body' => 'Monthly.', 'button_label' => 'Join'],
        ]],
    ]);
});

describe('US-PAGE-01 AC3 the rules of the sections', function () {
    it('counts a text in code points: the limit fits and one more is refused', function (string $type, string $field, int $limit) {
        $section = validSection($type, $this->has);
        $atLimit = str_repeat('م😀', $limit / 2);
        data_set($section['props'], $field, $atLimit);

        saveDraft($this->store, [$section])->assertOk()->assertJsonPath("data.draft_sections.0.props.{$field}", $atLimit);

        data_set($section['props'], $field, "{$atLimit}م");

        saveDraft($this->store, [$section], 2)->assertUnprocessable()->assertOnlyJsonValidationErrors("sections.0.props.{$field}");
    })->with([
        ['hero', 'heading', 80],
        ['hero', 'subheading', 240],
        ['hero', 'cta_label', 40],
        ['featured_products', 'heading', 60],
        ['product_grid', 'heading', 60],
        ['product_grid', 'lede', 200],
        ['categories_grid', 'heading', 120],
        ['banner', 'text', 200],
        ['banner', 'cta_label', 40],
        ['text_image', 'heading', 120],
        ['text_image', 'body', 2000],
        ['faq', 'heading', 120],
        ['faq', 'items.0.question', 200],
        ['faq', 'items.0.answer', 1000],
        ['newsletter_cta', 'heading', 60],
        ['newsletter_cta', 'body', 240],
        ['newsletter_cta', 'button_label', 30],
    ]);

    it('refuses a section without a required field', function (string $type, string $field) {
        $section = validSection($type, $this->has);
        data_forget($section['props'], $field);

        saveDraft($this->store, [$section])->assertUnprocessable()->assertOnlyJsonValidationErrors("sections.0.props.{$field}");
    })->with([
        ['hero', 'heading'],
        ['hero', 'subheading'],
        ['featured_products', 'heading'],
        ['featured_products', 'product_ids'],
        ['product_grid', 'heading'],
        ['categories_grid', 'category_ids'],
        ['banner', 'text'],
        ['text_image', 'body'],
        ['faq', 'items'],
        ['faq', 'items.0.question'],
        ['faq', 'items.0.answer'],
        ['newsletter_cta', 'heading'],
        ['newsletter_cta', 'body'],
        ['newsletter_cta', 'button_label'],
    ]);

    it('takes as many list entries as the limit and no more', function (string $type, string $prop, int $limit, Closure $entries) {
        $all = $entries($this->store, $limit + 1);
        $section = validSection($type, $this->has);
        $section['props'][$prop] = array_slice($all, 0, $limit);

        saveDraft($this->store, [$section])->assertOk();

        $section['props'][$prop] = $all;

        saveDraft($this->store, [$section], 2)->assertUnprocessable()->assertOnlyJsonValidationErrors("sections.0.props.{$prop}");
    })->with([
        'questions' => ['faq', 'items', 20, fn (Store $store, int $count) => array_fill(0, $count, ['question' => 'Why?', 'answer' => 'Because.'])],
        'products' => ['featured_products', 'product_ids', 8, fn (Store $store, int $count) => array_slice(insertActiveProducts($store, $count), 0, $count)],
        'categories' => ['categories_grid', 'category_ids', 12, fn (Store $store, int $count) => Category::factory()->subcategory()->count($count)->create()->modelKeys()],
    ]);

    it('takes 20 sections and no more, and an empty page', function () {
        $sections = array_map(fn () => validSection('product_grid', $this->has), range(1, 21));

        saveDraft($this->store, array_slice($sections, 0, 20))->assertOk()->assertJsonCount(20, 'data.draft_sections');
        saveDraft($this->store, $sections, 2)->assertUnprocessable()->assertOnlyJsonValidationErrors('sections');
        saveDraft($this->store, [], 2)->assertOk()->assertJsonPath('data.draft_sections', []);
    });

    it('takes a link to a path of this site of up to 500 characters', function (string $link) {
        $section = pageSection('banner', ['text' => 'Sale', 'cta_label' => 'Shop', 'cta_href' => $link]);

        saveDraft($this->store, [$section])->assertOk()->assertJsonPath('data.draft_sections.0.props.cta_href', $link);
    })->with([
        'the home page' => '/',
        'a query and a fragment' => '/s/acme?sort=new#top',
        '500 characters' => '/'.str_repeat('م', 499),
    ]);

    it('refuses any other link', function (string $link) {
        $section = pageSection('banner', ['text' => 'Sale', 'cta_label' => 'Shop', 'cta_href' => $link]);

        saveDraft($this->store, [$section])->assertUnprocessable()->assertOnlyJsonValidationErrors('sections.0.props.cta_href');
    })->with([
        'no leading slash' => 'shop',
        'a full address' => 'https://evil.example',
        'a protocol-relative address' => '//evil.example',
        'a backslash' => '/\\evil.example',
        'a tab' => "/\t/evil.example",
        'a C1 control character' => "/shop\u{85}x",
        'a null character' => "/shop\0x",
        '501 characters' => '/'.str_repeat('a', 500),
    ]);

    it('refuses a button with only one of its two fields, on the missing one', function (string $type, array $props, string $missing) {
        saveDraft($this->store, [pageSection($type, $props)])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors("sections.0.props.{$missing}");
    })->with([
        'hero without a link' => ['hero', ['heading' => 'Acme', 'subheading' => 'Cups', 'cta_label' => 'Shop'], 'cta_href'],
        'banner without a label' => ['banner', ['text' => 'Sale', 'cta_href' => '/shop'], 'cta_label'],
    ]);

    it('answers 422 to a wrong shape and saves nothing', function (Closure $body, array $errorKeys) {
        putDraft($this->store, ['draft_version_seen' => 1, ...$body($this->has)])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertOnlyJsonValidationErrors($errorKeys);

        $this->assertDatabaseCount('store_pages', 0);
    })->with([
        'no sections' => [fn () => [], ['sections']],
        'sections as a text' => [fn () => ['sections' => 'hero'], ['sections']],
        'sections as an object' => [fn (array $has) => ['sections' => ['first' => validSection('product_grid', $has)]], ['sections']],
        'sections as an empty object, which must not empty the draft' => [fn () => ['sections' => new stdClass], ['sections']],
        'sections that are not objects' => [
            fn () => ['sections' => [null, 'hero', 7]],
            ['sections.0.id', 'sections.0.type', 'sections.1.id', 'sections.1.type', 'sections.2.id', 'sections.2.type'],
        ],
        'an unknown type' => [fn () => ['sections' => [pageSection('text', ['body' => 'x'])]], ['sections.0.type']],
        'a type sent as a list' => [fn () => ['sections' => [[...pageSection('faq', []), 'type' => ['faq']]]], ['sections.0.type']],
        'an id that is not a UUID' => [fn (array $has) => ['sections' => [[...validSection('product_grid', $has), 'id' => 'first']]], ['sections.0.id']],
        'an id used twice, in another case' => [
            function (array $has) {
                $section = validSection('product_grid', $has);

                return ['sections' => [$section, [...$section, 'id' => strtoupper($section['id'])]]];
            },
            ['sections.1.id'],
        ],
        'a later id sent as a list' => [
            fn (array $has) => ['sections' => [validSection('product_grid', $has), [...validSection('product_grid', $has), 'id' => ['x']]]],
            ['sections.1.id'],
        ],
        'props as a text' => [fn () => ['sections' => [[...pageSection('banner', []), 'props' => 'Sale']]], ['sections.0.props.text']],
        'items as a text' => [fn () => ['sections' => [pageSection('faq', ['items' => 'Why?'])]], ['sections.0.props.items']],
        'items as an object' => [
            fn () => ['sections' => [pageSection('faq', ['items' => ['first' => ['question' => 'Why?', 'answer' => 'So.']]])]],
            ['sections.0.props.items'],
        ],
        'an item that is null' => [
            fn () => ['sections' => [pageSection('faq', ['items' => [null]])]],
            ['sections.0.props.items.0', 'sections.0.props.items.0.question', 'sections.0.props.items.0.answer'],
        ],
        'a heading that is a number' => [fn () => ['sections' => [pageSection('product_grid', ['heading' => 7])]], ['sections.0.props.heading']],
        'an optional text that is a list' => [
            fn () => ['sections' => [pageSection('product_grid', ['heading' => 'All', 'lede' => []])]],
            ['sections.0.props.lede'],
        ],
        'show_filter as a word' => [
            fn () => ['sections' => [pageSection('product_grid', ['heading' => 'All', 'show_filter' => 'yes'])]],
            ['sections.0.props.show_filter'],
        ],
        'a photo on an unknown side' => [
            fn (array $has) => ['sections' => [pageSection('text_image', ['body' => 'x', 'image_key' => $has['photo'], 'image_side' => 'top'])]],
            ['sections.0.props.image_side'],
        ],
        'a photo key that is a number' => [
            fn () => ['sections' => [pageSection('text_image', ['body' => 'x', 'image_key' => 7])]],
            ['sections.0.props.image_key'],
        ],
        'a null character in a text' => [fn () => ['sections' => [pageSection('product_grid', ['heading' => "A\0B"])]], ['sections.0.props.heading']],
        'a null character in an answer' => [
            fn () => ['sections' => [pageSection('faq', ['items' => [['question' => 'Why?', 'answer' => "A\0B"]]])]],
            ['sections.0.props.items.0.answer'],
        ],
        'a null character in a photo key' => [
            fn () => ['sections' => [pageSection('text_image', ['body' => 'x', 'image_key' => "a\0b"])]],
            ['sections.0.props.image_key'],
        ],
        'product ids as an object' => [
            fn (array $has) => ['sections' => [pageSection('featured_products', ['heading' => 'F', 'product_ids' => ['a' => $has['product']]])]],
            ['sections.0.props.product_ids'],
        ],
        'a product id as a text' => [
            fn (array $has) => ['sections' => [pageSection('featured_products', ['heading' => 'F', 'product_ids' => [(string) $has['product']]])]],
            ['sections.0.props.product_ids.0'],
        ],
        'a product id too big for the database' => [
            fn () => ['sections' => [pageSection('featured_products', ['heading' => 'F', 'product_ids' => [1.0e20]])]],
            ['sections.0.props.product_ids.0'],
        ],
        'a product id that is null' => [
            fn () => ['sections' => [pageSection('featured_products', ['heading' => 'F', 'product_ids' => [null]])]],
            ['sections.0.props.product_ids.0'],
        ],
        'a product id that is a list' => [
            fn () => ['sections' => [pageSection('featured_products', ['heading' => 'F', 'product_ids' => [[1]]])]],
            ['sections.0.props.product_ids.0'],
        ],
        'the same product twice' => [
            fn (array $has) => ['sections' => [pageSection('featured_products', ['heading' => 'F', 'product_ids' => [$has['product'], $has['product']]])]],
            ['sections.0.props.product_ids.0', 'sections.0.props.product_ids.1'],
        ],
    ]);

    it('answers 422, not a server error, to a body that cannot be decoded as UTF-8 JSON', function () {
        $this->actingAs($this->store->owner)->call('PUT', '/api/vendor/page/draft', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], content: "{\"draft_version_seen\":1,\"sections\":[\"\xff\"]}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sections');
    });

    it('needs the version the page saw, as a number', function (array $body) {
        putDraft($this->store, [...$body, 'sections' => []])
            ->assertUnprocessable()
            ->assertOnlyJsonValidationErrors('draft_version_seen');
    })->with([
        'missing' => [[]],
        'a text' => [['draft_version_seen' => '1']],
    ]);
});

describe('US-PAGE-01 AC4 the picks', function () {
    it('refuses a new pick of another store like one that does not exist', function (string $type, string $prop, string $errorKey, Closure $picks) {
        [$notAllowed, $missing] = $picks();
        $messageFor = function (mixed $pick) use ($type, $prop, $errorKey): array {
            $section = validSection($type, $this->has);
            $section['props'][$prop] = $pick;

            return saveDraft($this->store, [$section])->assertUnprocessable()
                ->assertOnlyJsonValidationErrors("sections.0.props.{$errorKey}")
                ->json('errors');
        };

        expect($messageFor($notAllowed))->toBe($messageFor($missing));
        $this->assertDatabaseCount('store_pages', 0);
    })->with([
        'a product' => ['featured_products', 'product_ids', 'product_ids.0', fn () => [
            [Product::factory()->active()->create()->id],
            [999999],
        ]],
        'a photo' => ['text_image', 'image_key', 'image_key', fn () => [
            ProductImage::factory()->create()->object_key,
            'products/999999/missing',
        ]],
        'a top-level category' => ['categories_grid', 'category_ids', 'category_ids.0', fn () => [
            [Category::factory()->create()->id],
            [999999],
        ]],
    ]);

    it("takes the store's own products and photos in any status, and an inactive subcategory", function () {
        $archived = Product::factory()->for($this->store)->archived()->create();
        $draft = Product::factory()->for($this->store)->create();
        $photo = ProductImage::factory()->for($archived)->create();
        $category = Category::factory()->subcategory()->inactive()->create();

        saveDraft($this->store, [
            pageSection('featured_products', ['heading' => 'F', 'product_ids' => [$archived->id, $draft->id]]),
            pageSection('text_image', ['body' => 'x', 'image_key' => $photo->object_key]),
            pageSection('categories_grid', ['category_ids' => [$category->id]]),
        ])->assertOk();
    });

    it('keeps a pick that was deleted since, or whose category moved to the top level', function (string $column) {
        $moved = Category::factory()->subcategory()->create();
        $sections = [
            pageSection('featured_products', ['heading' => 'F', 'product_ids' => [999999]]),
            pageSection('hero', ['heading' => 'Acme', 'subheading' => 'Cups', 'image_key' => 'products/1/deleted']),
            pageSection('categories_grid', ['category_ids' => [999998, $moved->id]]),
        ];
        StorePage::factory()->for($this->store)->create([$column => $sections]);
        $moved->update(['parent_id' => null]);
        $sections[0]['props']['heading'] = 'Favourites';

        saveDraft($this->store, $sections)->assertOk()->assertJsonPath('data.draft_version', 2);
    })->with([
        'in the draft' => 'draft_sections',
        'on the published page only, which discarding brings back' => 'published_sections',
    ]);

    it('checks any number of picks with the same number of queries', function () {
        $products = array_slice(insertActiveProducts($this->store, 8), 0, 8);
        $categories = Category::factory()->subcategory()->count(12)->create()->modelKeys();
        $photos = ProductImage::factory()->for(Product::findOrFail($products[0]))->count(3)->create()->pluck('object_key');
        $queriesFor = function (array $sections, int $versionSeen): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            saveDraft($this->store, $sections, $versionSeen)->assertOk();

            return count(DB::getQueryLog());
        };

        $few = $queriesFor([pageSection('featured_products', ['heading' => 'F', 'product_ids' => [$products[0]]])], 1);
        $many = $queriesFor([
            pageSection('featured_products', ['heading' => 'F', 'product_ids' => $products]),
            pageSection('categories_grid', ['category_ids' => $categories]),
            ...$photos->map(fn (string $key) => pageSection('text_image', ['body' => 'x', 'image_key' => $key]))->all(),
        ], 2);

        expect($many)->toBe($few);
    });
});

describe('US-PAGE-01 AC2 saving the draft', function () {
    it('creates the row on the first save, publishes nothing and touches no other store', function () {
        $others = StorePage::factory()->create(['draft_sections' => [pageSection('product_grid', ['heading' => 'Theirs'])]]);
        $this->travelTo('2026-12-27 10:00:00');

        saveDraft($this->store, [validSection('hero', $this->has)])
            ->assertOk()
            ->assertJsonPath('data.draft_version', 2)
            ->assertJsonPath('data.draft_saved_at', '2026-12-27T10:00:00+00:00')
            ->assertJsonPath('data.published_sections', [])
            ->assertJsonPath('data.published_at', null)
            ->assertJsonMissingPath('data.goods');

        expect($others->fresh()->draft_sections[0]['props']['heading'])->toBe('Theirs');
    });

    it('changes the draft and not what shoppers see', function () {
        $published = [pageSection('product_grid', ['heading' => 'All products', 'show_filter' => true])];
        StorePage::factory()->for($this->store)->published($published)->create();

        saveDraft($this->store, [validSection('hero', $this->has)])->assertOk();

        expect($this->getJson("/api/stores/{$this->store->slug}")->assertOk()->json('data.page.sections'))->toEqual($published);
        Queue::assertNothingPushed();
    });

    it('answers the saved draft sent again without a change, whatever the version', function () {
        $sections = [validSection('hero', $this->has)];
        $this->travelTo('2026-12-27 10:00:00');
        saveDraft($this->store, $sections)->assertOk();
        $this->travelTo('2026-12-27 11:00:00');

        saveDraft($this->store, $sections, 1)
            ->assertOk()
            ->assertJsonPath('data.draft_version', 2)
            ->assertJsonPath('data.draft_saved_at', '2026-12-27T10:00:00+00:00');
    });

    it('sees another order or another type as a change', function (Closure $drafts) {
        [$stored, $sent] = $drafts(insertActiveProducts($this->store, 2));
        StorePage::factory()->for($this->store)->create(['draft_sections' => $stored, 'draft_version' => 3]);

        saveDraft($this->store, $sent, 2)->assertConflict()->assertJsonPath('code', 'PAGE_CHANGED');
    })->with([
        'sections swapped' => [function () {
            $sections = [pageSection('banner', ['text' => 'A']), pageSection('banner', ['text' => 'B'])];

            return [$sections, array_reverse($sections)];
        }],
        'picks swapped' => [function (array $ids) {
            $section = pageSection('featured_products', ['heading' => 'F', 'product_ids' => $ids]);
            $swapped = $section;
            $swapped['props']['product_ids'] = array_reverse($ids);

            return [[$section], [$swapped]];
        }],
        'an id stored as a text' => [function (array $ids) {
            $section = pageSection('featured_products', ['heading' => 'F', 'product_ids' => [$ids[0]]]);
            $asText = $section;
            $asText['props']['product_ids'] = [(string) $ids[0]];

            return [[$asText], [$section]];
        }],
    ]);

    it('refuses a second tab that saw an older version, before it judges the picks', function () {
        $first = [validSection('hero', $this->has)];
        saveDraft($this->store, $first)->assertOk();

        saveDraft($this->store, [pageSection('featured_products', ['heading' => 'F', 'product_ids' => [999999]])])
            ->assertConflict()
            ->assertJsonPath('code', 'PAGE_CHANGED')
            ->assertJsonMissingPath('details');

        expect(pageRowOf($this->store))->draft_version->toBe(2)->draft_sections->toEqual($first);
    });

    it('reads the version under the lock, so a save that lands just before it wins', function () {
        StorePage::factory()->for($this->store)->create();
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'for update')) {
                DB::table('store_pages')->update(['draft_version' => 2]);
            }
        });

        saveDraft($this->store, [validSection('hero', $this->has)])->assertConflict();

        expect(pageRowOf($this->store)->draft_sections)->toBe([]);
    });

    it('saves when another first save creates the row at the same moment', function () {
        $otherSaveRan = false;
        DB::connection()->beforeExecuting(function (string $query) use (&$otherSaveRan): void {
            if (str_starts_with($query, 'insert into "store_pages"')) {
                $otherSaveRan = DB::insert('INSERT INTO store_pages (store_id) VALUES (?)', [$this->store->id]);
            }
        });

        saveDraft($this->store, [validSection('hero', $this->has)])->assertOk()->assertJsonPath('data.draft_version', 2);

        expect($otherSaveRan)->toBeTrue();
    });
});

describe('US-PAGE-01 who may write the page', function () {
    it('lets a store that is not live yet save and publish', function (string $status) {
        $store = Store::factory()->{$status}()->create();
        $sections = [pageSection('banner', ['text' => 'Soon'])];

        putDraft($store, ['store_id' => $store->id, 'draft_version_seen' => 1, 'sections' => $sections])->assertOk();
        $this->postJson('/api/vendor/page/publish', ['store_id' => $store->id, 'draft_version_seen' => 2])->assertOk();
    })->with(['pending', 'rejected']);

    it('lets the demo seller change the demo page', function () {
        $store = Store::factory()->sellable()->for(User::factory()->demo(DemoRole::Vendor), 'owner')->create();

        saveDraft($store, [pageSection('banner', ['text' => 'Hello'])])->assertOk();
    });

    it('refuses a change that must not happen and keeps the page', function (string $method, string $uri, Closure $setup, int $status, string $code) {
        StorePage::factory()->for($this->store)->create(['draft_sections' => [validSection('product_grid', $this->has)]]);
        $before = pageRowOf($this->store)->toArray();
        $body = ['draft_version_seen' => 1, 'sections' => [], ...$setup($this->store)];

        $this->json($method, $uri, $body)->assertStatus($status)->assertJsonPath('code', $code);

        expect(pageRowOf($this->store)->toArray())->toBe($before);
    })->with([
        'saving' => ['PUT', '/api/vendor/page/draft'],
        'publishing' => ['POST', '/api/vendor/page/publish'],
    ])->with([
        'as a guest' => [fn () => [], 401, 'UNAUTHENTICATED'],
        'as a shopper' => [function () {
            test()->actingAs(User::factory()->create());

            return [];
        }, 403, 'FORBIDDEN'],
        'while suspended' => [function (Store $store) {
            suspendStore($store);
            test()->actingAs($store->owner);

            return [];
        }, 403, 'STORE_NOT_WRITABLE'],
        'for a store that is no longer theirs' => [function (Store $store) {
            test()->actingAs($store->owner);

            return ['store_id' => $store->id + 1];
        }, 409, 'STORE_CHANGED'],
    ]);
});
