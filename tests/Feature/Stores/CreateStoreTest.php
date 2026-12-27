<?php

use App\Domain\Identity\Models\User;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Actions\CreateStore;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('US-STORE-01 FR-006 create store', function () {
    it('creates a pending store and records its vendor creation history', function () {
        $owner = User::factory()->create();

        $response = $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
        ]);

        $response->assertCreated()->assertJsonPath('data.status', 'pending');
        $store = Store::query()->where('owner_id', $owner->id)->firstOrFail();
        expect($store->submitted_at)->toEqual(now());
        expect(StoreStatusChange::query()->where('store_id', $store->id)->count())->toBe(1);

        $change = StoreStatusChange::query()->where('store_id', $store->id)->sole();
        expect($change->from_status)->toBeNull();
        expect($change->to_status->value)->toBe('pending');
        expect($change->actor_type->value)->toBe('vendor');
        expect($change->actor_id)->toBe($owner->id);
    });

    it('creates the US4 FR-017 default published landing page', function () {
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
        ])->assertCreated();

        $store = Store::query()->where('owner_id', $owner->id)->firstOrFail();
        $page = StorePage::query()->where('store_id', $store->id)->sole();
        expect($page->schema_version)->toBe(1)
            ->and($page->published_at)->toEqual(now())
            ->and($page->draft_saved_at)->toEqual(now())
            ->and($page->draft_sections)->toBe($page->published_sections)
            ->and($page->draft_sections)->toHaveCount(2);

        $sections = $page->draft_sections;
        expect($sections[0]['type'])->toBe('hero')
            ->and($sections[0]['props'])->toBe(['heading' => 'Ada Shop', 'subheading' => 'A shop of Ada.'])
            ->and($sections[1]['type'])->toBe('product_grid')
            ->and($sections[1]['props'])->toBe(['heading' => 'All products', 'show_filter' => true]);

        $sectionIds = array_column($sections, 'id');
        expect($sectionIds)->toHaveCount(2)
            ->and($sectionIds[0])->not->toBe($sectionIds[1])
            ->and(Str::isUuid($sectionIds[0]))->toBeTrue()
            ->and(Str::isUuid($sectionIds[1]))->toBeTrue();
    });

    it('writes the All products heading in Arabic for an Arabic seller', function () {
        $owner = User::factory()->create();

        $this->actingAs($owner)->withHeader('Accept-Language', 'ar-EG,ar;q=0.9,en;q=0.8')->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
        ])->assertCreated();

        $sections = StorePage::query()->where('store_id', $owner->store()->sole()->id)->sole()->published_sections;

        expect($sections[1]['props']['heading'])->toBe('كل المنتجات');
    });

    it('cuts a long description for the hero subheading', function () {
        $owner = User::factory()->create();
        // 238 known characters, then the space that falls on the cut, then more text.
        $prefix = mb_substr(str_repeat('نُحوّ الأزياء العَرَبية ', 20), 0, 238);
        $description = $prefix.' '.'العربية الجميلة';

        expect(mb_strlen($prefix))->toBe(238)
            ->and(mb_substr($description, 238, 1))->toBe(' ')
            ->and(mb_strlen($description))->toBeGreaterThan(240);

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'متجر الأزياء العربية',
            'slug' => 'arabic-shop',
            'description' => $description,
        ])->assertCreated();

        $store = Store::query()->where('owner_id', $owner->id)->firstOrFail();
        $sections = StorePage::query()->where('store_id', $store->id)->sole()->draft_sections;
        $subheading = $sections[0]['props']['subheading'];

        expect($subheading)->toBe($prefix.'…')
            ->and(mb_strlen($subheading))->toBe(239)
            ->and($subheading)->toEndWith('…');
    });

    it('keeps a description of exactly the section limit intact', function () {
        $owner = User::factory()->create();
        $description = str_repeat('متجِر', 48);

        expect(mb_strlen($description))->toBe(240);

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'متجر الأزياء العربية',
            'slug' => 'arabic-shop',
            'description' => $description,
        ])->assertCreated();

        $store = Store::query()->where('owner_id', $owner->id)->firstOrFail();
        $sections = StorePage::query()->where('store_id', $store->id)->sole()->draft_sections;

        expect($sections[0]['props']['subheading'])->toBe($description);
    });

    it('allows only one store per owner', function () {
        $store = Store::factory()->create();
        $owner = User::findOrFail($store->owner_id);

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'Second',
            'slug' => 'second',
            'description' => 'A second shop.',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'STORE_ALREADY_EXISTS');
    });

    it('rejects invalid and taken slugs', function (string $slug, bool $taken) {
        if ($taken) {
            Store::factory()->create(['slug' => $slug]);
        }

        $this->actingAs(User::factory()->create())->postJson('/api/stores', [
            'name' => 'Shop',
            'slug' => $slug,
            'description' => 'A shop.',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('slug');
    })->with([
        'uppercase and space' => ['Bad Slug', false],
        'already taken' => ['already-used', true],
    ]);

    it('answers 422 STORE_ALREADY_EXISTS, not a taken address, when an owner sends their own address again', function () {
        $store = Store::factory()->create(['slug' => 'ada-shop']);

        $this->actingAs($store->owner)->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'STORE_ALREADY_EXISTS');
    });

    it('throttles the sixth store registration request in an hour', function () {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $responses = [];

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $responses[] = $this->postJson('/api/stores', [
                'name' => 'Shop '.$attempt,
                'slug' => 'shop-'.$attempt,
                'description' => 'A shop.',
            ]);
        }

        $responses[0]->assertCreated();
        $responses[5]->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });

    it('requires authentication', function () {
        $this->postJson('/api/stores', [
            'name' => 'Shop',
            'slug' => 'shop',
            'description' => 'A shop.',
        ])->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});

describe('US-STORE-01 FR-005 store limits', function () {
    it('accepts a name of exactly the store limit', function (string $name, string $slug) {
        $this->actingAs(User::factory()->create())->postJson('/api/stores', [
            'name' => $name,
            'slug' => $slug,
            'description' => 'A shop.',
        ])->assertCreated()
            ->assertJsonPath('data.name', $name);
    })->with([
        'latin letters' => [str_repeat('a', 20), 'latin-name'],
        'arabic letters' => ['متجر الأزياء العربية', 'arabic-name'],
    ]);

    it('rejects a name longer than the store limit', function () {
        $this->actingAs(User::factory()->create())->postJson('/api/stores', [
            'name' => str_repeat('a', 21),
            'slug' => 'too-long-name',
            'description' => 'A shop.',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('name');
    });

    it('requires a description', function (array $payload) {
        $this->actingAs(User::factory()->create())->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            ...$payload,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('description');
    })->with([
        'missing' => [[]],
        'null' => [['description' => null]],
        'blank' => [['description' => '   ']],
    ]);

    it('accepts a description of exactly the store limit', function () {
        $description = str_repeat('متجِر', 400);

        expect(mb_strlen($description))->toBe(2000);

        $this->actingAs(User::factory()->create())->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => $description,
        ])->assertCreated()
            ->assertJsonPath('data.description', $description);
    });

    it('rejects a description longer than the store limit', function () {
        $description = str_repeat('متجِر', 400).'أ';

        expect(mb_strlen($description))->toBe(2001);

        $this->actingAs(User::factory()->create())->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => $description,
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('description');
    });
});

describe('US-STORE-01 two requests at once', function () {
    // A competitor saved in a `creating` hook arrives between the validation and this request's insert.
    it('answers the same 422 on the slug whether the address was taken before or during the request', function (Closure $takeAddress) {
        $owner = User::factory()->create();
        $takeAddress();

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
        ])->assertStatus(422)
            ->assertExactJson([
                'code' => 'VALIDATION_FAILED',
                'message' => 'The slug has already been taken.',
                'errors' => ['slug' => ['The slug has already been taken.']],
            ]);

        $this->assertDatabaseMissing('stores', ['owner_id' => $owner->id]);
    })->with([
        'before the request' => [fn () => Store::factory()->create(['slug' => 'ada-shop'])],
        'by another user during it' => [fn () => Store::creating(function (Store $store): void {
            Store::factory()->createQuietly(['slug' => $store->slug]);
        })],
    ]);

    it('answers 422 STORE_ALREADY_EXISTS when the same user opened a store first', function () {
        $owner = User::factory()->create();
        Store::creating(function (Store $store): void {
            Store::factory()->createQuietly(['owner_id' => $store->owner_id]);
        });

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
        ])->assertStatus(422)
            ->assertJsonPath('code', 'STORE_ALREADY_EXISTS');
    });

    it('does not turn another unique violation into a validation error', function () {
        StorePage::creating(function (StorePage $page): void {
            StorePage::factory()->createQuietly(['store_id' => $page->store_id]);
        });

        expect(fn () => app(CreateStore::class)->handle(User::factory()->create(), 'Ada Shop', 'ada-shop', 'A shop of Ada.'))
            ->toThrow(UniqueConstraintViolationException::class);
    });
});

describe('US-PAGE-02 color and typeface of a new store', function () {
    it('saves the color lower-cased with the typeface and nothing else', function () {
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
            'theme' => ['primary_color' => '#AbCdEf', 'font' => 'fredoka', 'on_color' => '#000000'],
        ])->assertCreated()
            ->assertJsonPath('data.theme.primary_color', '#abcdef')
            ->assertJsonPath('data.theme.font', 'fredoka');

        expect(Store::query()->where('owner_id', $owner->id)->sole()->theme)
            ->toEqual(['primary_color' => '#abcdef', 'font' => 'fredoka']);
    });

    it('answers an empty theme as an object when none was picked', function () {
        $response = $this->actingAs(User::factory()->create())->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
        ])->assertCreated();

        expect($response->getContent())->toContain('"theme":{}');
    });

    it('answers 422 and opens no store when the typeface is unknown', function () {
        $owner = User::factory()->create();

        $this->actingAs($owner)->postJson('/api/stores', [
            'name' => 'Ada Shop',
            'slug' => 'ada-shop',
            'description' => 'A shop of Ada.',
            'theme' => ['primary_color' => '#abcdef', 'font' => 'comic-sans'],
        ])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('theme.font');

        $this->assertDatabaseMissing('stores', ['owner_id' => $owner->id]);
    });
});
