<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Facades\DB;

describe('US-STORE-01 web address check', function () {
    it('says a free address is available, trimmed and lower-cased', function () {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/store-slugs/%20Ada-Shop%20')
            ->assertOk()
            ->assertExactJson(['data' => ['slug' => 'ada-shop', 'available' => true, 'suggestion' => null]]);
    });

    it('suggests the first free number for a taken address', function (string $slug, array $taken, string $suggestion) {
        foreach ($taken as $takenSlug) {
            Store::factory()->create(['slug' => $takenSlug]);
        }

        $this->actingAs(User::factory()->create())
            ->getJson("/api/store-slugs/{$slug}")
            ->assertOk()
            ->assertExactJson(['data' => ['slug' => $slug, 'available' => false, 'suggestion' => $suggestion]]);
    })->with([
        'no number taken' => ['ada-shop', ['ada-shop'], 'ada-shop-2'],
        'a gap in the numbers' => ['ada-shop', ['ada-shop', 'ada-shop-2', 'ada-shop-4'], 'ada-shop-3'],
        'an address that ends in a number' => ['shop-2', ['shop-2'], 'shop-2-2'],
        'the longest address, cut to make room' => [str_repeat('a', 80), [str_repeat('a', 80)], str_repeat('a', 78).'-2'],
        'a cut that would leave a double hyphen' => [str_repeat('a', 77).'-bb', [str_repeat('a', 77).'-bb'], str_repeat('a', 77).'-2'],
    ]);

    it('goes past a long run of taken numbers without a query for each', function () {
        Store::factory()->create(['slug' => 'ada-shop']);
        Store::factory()->count(60)->sequence(fn (Sequence $sequence) => ['slug' => 'ada-shop-'.($sequence->index + 2)])->create();
        $user = User::factory()->create();
        DB::enableQueryLog();

        $this->actingAs($user)->getJson('/api/store-slugs/ada-shop')
            ->assertOk()
            ->assertJsonPath('data.suggestion', 'ada-shop-62');

        expect(count(DB::getQueryLog()))->toBeLessThan(10);
    });

    it('answers 422 on the slug for a badly written address', function (string $slug) {
        $this->actingAs(User::factory()->create())
            ->getJson('/api/store-slugs/'.rawurlencode($slug))
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('slug');
    })->with([
        'a space inside' => 'ada shop',
        'a slash' => 'ada/shop',
        'a double hyphen' => 'ada--shop',
        'a leading hyphen' => '-ada',
        'a trailing hyphen' => 'ada-',
        'letters outside a-z' => 'متجر',
        'only spaces' => '  ',
        'too long' => str_repeat('a', 81),
    ]);

    it('answers 401 without a signed-in user', function () {
        $this->getJson('/api/store-slugs/ada-shop')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('answers 429 to the 61st check in a minute, for that user only', function () {
        $user = User::factory()->create();
        $this->actingAs($user);

        for ($check = 1; $check <= 60; $check++) {
            $this->getJson('/api/store-slugs/ada-shop')->assertOk();
        }

        $this->getJson('/api/store-slugs/ada-shop')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        $this->actingAs(User::factory()->create())->getJson('/api/store-slugs/ada-shop')->assertOk();
    });
});
