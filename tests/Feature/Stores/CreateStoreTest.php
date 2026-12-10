<?php

use App\Domain\Identity\Models\User;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('US-STORE-01 FR-006 create store', function () {
    it('creates a pending store and records its vendor creation history', function () {
        $owner = User::factory()->create();

        $response = $this->actingAs($owner)->postJson('/api/stores', ['name' => 'Ada Shop', 'slug' => 'ada-shop']);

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

        $this->actingAs($owner)->postJson('/api/stores', ['name' => 'Ada Shop', 'slug' => 'ada-shop'])->assertCreated();

        $store = Store::query()->where('owner_id', $owner->id)->firstOrFail();
        $page = StorePage::query()->where('store_id', $store->id)->sole();
        expect($page->schema_version)->toBe(1)
            ->and($page->published_at)->not->toBeNull()
            ->and($page->draft_sections)->toBe($page->published_sections)
            ->and($page->draft_sections)->toHaveCount(2);

        $sections = $page->draft_sections;
        expect($sections[0]['type'])->toBe('hero')
            ->and($sections[0]['props'])->toBe(['heading' => 'Ada Shop'])
            ->and($sections[1]['type'])->toBe('featured_products')
            ->and($sections[1]['props'])->toBe(['heading' => 'Featured products', 'product_ids' => []]);

        $sectionIds = array_column($sections, 'id');
        expect($sectionIds)->toHaveCount(2)
            ->and($sectionIds[0])->not->toBe($sectionIds[1])
            ->and(Str::isUuid($sectionIds[0]))->toBeTrue()
            ->and(Str::isUuid($sectionIds[1]))->toBeTrue();
    });

    it('allows only one store per owner', function () {
        $store = Store::factory()->create();
        $owner = User::findOrFail($store->owner_id);

        $this->actingAs($owner)->postJson('/api/stores', ['name' => 'Second', 'slug' => 'second'])->assertStatus(422)
            ->assertJsonPath('code', 'STORE_ALREADY_EXISTS');
    });

    it('rejects invalid and taken slugs', function (string $slug, bool $taken) {
        if ($taken) {
            Store::factory()->create(['slug' => $slug]);
        }

        $this->actingAs(User::factory()->create())->postJson('/api/stores', ['name' => 'Shop', 'slug' => $slug])->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('slug');
    })->with([
        'uppercase and space' => ['Bad Slug', false],
        'already taken' => ['already-used', true],
    ]);

    it('throttles the sixth store registration request in an hour', function () {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $responses = [];

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $responses[] = $this->postJson('/api/stores', ['name' => 'Shop '.$attempt, 'slug' => 'shop-'.$attempt]);
        }

        $responses[0]->assertCreated();
        $responses[5]->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });

    it('requires authentication', function () {
        $this->postJson('/api/stores', ['name' => 'Shop', 'slug' => 'shop'])->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });
});
