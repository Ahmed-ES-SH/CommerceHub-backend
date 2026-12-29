<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Newsletter\Support\UnsubscribeSignature;
use App\Domain\Stores\Models\Store;
use Illuminate\Encryption\MissingAppKeyException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;

/*
 * `GET` and `POST /api/newsletter/unsubscribe` (US-NEWS-02, contracts/public.md §Newsletter): only a
 * link that was signed for this store and address does anything, and only the `POST` changes it.
 */

/**
 * The three values of the link that the store's export gives this address.
 *
 * @return array{store: string, email: string, signature: string}
 */
function unsubscribeLink(Store $store, string $email): array
{
    return ['store' => (string) $store->id, 'email' => $email, 'signature' => UnsubscribeSignature::sign($store->id, $email)];
}

/**
 * @param  array<string, mixed>  $link
 */
function openLink(array $link): TestResponse
{
    return test()->getJson('/api/newsletter/unsubscribe?'.http_build_query($link));
}

/**
 * @param  array<string, mixed>  $link
 */
function pressUnsubscribe(array $link): TestResponse
{
    return test()->postJson('/api/newsletter/unsubscribe', $link);
}

describe('US-NEWS-02 opening the link', function () {
    it('shows the address and the public store card, and changes nothing', function () {
        $store = Store::factory()->sellable()->create();
        Product::factory()->for($store)->active()->count(2)->create();
        $subscriber = NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona@example.com']);
        $publicCard = $this->getJson("/api/stores/{$store->slug}")->assertOk()->json('data.store');

        openLink(unsubscribeLink($store, 'Mona@Example.com'))
            ->assertOk()
            ->assertExactJson(['data' => ['email' => 'mona@example.com', 'store' => ['name' => $store->name, 'card' => $publicCard]]])
            ->assertJsonPath('data.store.card.product_count', 2);

        expect($subscriber->refresh()->unsubscribed_at)->toBeNull();
    });

    it('shows only the name of a store that cannot sell', function (string $state) {
        $store = Store::factory()->{$state}()->create();

        openLink(unsubscribeLink($store, 'mona@example.com'))
            ->assertOk()
            ->assertExactJson(['data' => ['email' => 'mona@example.com', 'store' => ['name' => $store->name, 'card' => null]]]);
    })->with(['pending', 'rejected', 'suspended']);
});

describe('US-NEWS-02 unsubscribing', function () {
    it('takes the address off that store\'s list only, and keeps the first date', function () {
        $this->freezeSecond();
        $store = Store::factory()->sellable()->create();
        $subscriber = NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona@example.com']);
        $neighbour = NewsletterSubscriber::factory()->for($store)->create(['email' => 'omar@example.com']);
        $elsewhere = NewsletterSubscriber::factory()->create(['email' => 'mona@example.com']);
        $leftAt = now();

        pressUnsubscribe(unsubscribeLink($store, 'mona@example.com'))->assertOk()->assertExactJson(['data' => ['status' => 'unsubscribed']]);
        $this->travel(1)->days();
        pressUnsubscribe(unsubscribeLink($store, 'mona@example.com'))->assertOk()->assertExactJson(['data' => ['status' => 'unsubscribed']]);

        expect($subscriber->refresh()->unsubscribed_at->equalTo($leftAt))->toBeTrue()
            ->and($neighbour->refresh()->unsubscribed_at)->toBeNull()
            ->and($elsewhere->refresh()->unsubscribed_at)->toBeNull();
    });

    it('gives an address that was never on the list the same answer', function () {
        pressUnsubscribe(unsubscribeLink(Store::factory()->sellable()->create(), 'nobody@example.com'))
            ->assertOk()
            ->assertExactJson(['data' => ['status' => 'unsubscribed']]);

        expect(NewsletterSubscriber::query()->count())->toBe(0);
    });

    it('works for a suspended store', function () {
        $store = Store::factory()->suspended()->create();
        $subscriber = NewsletterSubscriber::factory()->for($store)->create();

        pressUnsubscribe(unsubscribeLink($store, $subscriber->email))->assertOk();

        expect($subscriber->refresh()->unsubscribed_at)->not->toBeNull();
    });

    it('works for a deleted store, and never reaches a new one on the same web address', function () {
        $deleted = Store::factory()->sellable()->create(['slug' => 'copper-kettle']);
        NewsletterSubscriber::factory()->for($deleted)->create(['email' => 'mona@example.com']);
        $link = unsubscribeLink($deleted, 'mona@example.com');
        $deleted->delete();
        $successor = Store::factory()->sellable()->create(['slug' => 'copper-kettle']);
        $newSubscriber = NewsletterSubscriber::factory()->for($successor)->create(['email' => 'mona@example.com']);

        openLink($link)->assertOk()->assertExactJson(['data' => ['email' => 'mona@example.com', 'store' => null]]);
        pressUnsubscribe($link)->assertOk()->assertExactJson(['data' => ['status' => 'unsubscribed']]);

        expect($newSubscriber->refresh()->unsubscribed_at)->toBeNull();
    });
});

describe('US-NEWS-02 a link that does not check out', function () {
    it('is refused with 403 before the database is asked anything', function (Closure $change) {
        $store = Store::factory()->sellable()->create();
        $subscriber = NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona@example.com']);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'omar@example.com']);
        $link = $change(unsubscribeLink($store, 'mona@example.com'));
        DB::enableQueryLog();

        openLink($link)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
        pressUnsubscribe($link)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        expect(DB::getQueryLog())->toBe([])
            ->and($subscriber->refresh()->unsubscribed_at)->toBeNull();
    })->with([
        'another store' => [fn (array $link) => [...$link, 'store' => (string) ($link['store'] + 1)]],
        'another address' => [fn (array $link) => [...$link, 'email' => 'omar@example.com']],
        'another signature' => [fn (array $link) => [...$link, 'signature' => str_repeat('0', 64)]],
        'a cut signature' => [fn (array $link) => [...$link, 'signature' => substr($link['signature'], 0, -1)]],
        'no store' => [fn (array $link) => array_diff_key($link, ['store' => null])],
        'no address' => [fn (array $link) => array_diff_key($link, ['email' => null])],
        'no signature' => [fn (array $link) => array_diff_key($link, ['signature' => null])],
        'a list of stores' => [fn (array $link) => [...$link, 'store' => [$link['store']]]],
        'a list of addresses' => [fn (array $link) => [...$link, 'email' => [$link['email']]]],
        'a list of signatures' => [fn (array $link) => [...$link, 'signature' => [$link['signature']]]],
        'a store id with a zero in front' => [fn (array $link) => [...$link, 'store' => "0{$link['store']}"]],
        'a store id with a sign' => [fn (array $link) => [...$link, 'store' => "+{$link['store']}"]],
        'a store id with a fraction' => [fn (array $link) => [...$link, 'store' => "{$link['store']}.0"]],
        'a store id with text after it' => [fn (array $link) => [...$link, 'store' => "{$link['store']}abc"]],
    ]);

    it('takes the store id as a string only, as a link carries it', function () {
        $link = unsubscribeLink(Store::factory()->sellable()->create(), 'mona@example.com');

        pressUnsubscribe([...$link, 'store' => (int) $link['store']])->assertForbidden();
    });
});

describe('US-NEWS-02 links that were already sent', function () {
    // The signature is written out: a change to what is signed would break every link in every file.
    it('keep working', function () {
        config(['app.key' => 'a-fixed-key']);
        Store::factory()->sellable()->create(['id' => 4242]);

        openLink([
            'store' => '4242',
            'email' => 'mona@example.com',
            'signature' => hash_hmac('sha256', "newsletter-unsubscribe\n4242\nmona@example.com", 'a-fixed-key'),
        ])->assertOk();
    });

    it('keep working after the app key changes, while the old one is listed', function () {
        $store = Store::factory()->sellable()->create();
        config(['app.key' => 'the-old-key']);
        $link = unsubscribeLink($store, 'mona@example.com');
        config(['app.key' => 'the-new-key']);

        openLink($link)->assertForbidden();
        config(['app.previous_keys' => ['an-older-key', 'the-old-key']]);

        openLink($link)->assertOk();
        pressUnsubscribe($link)->assertOk();
    });

    it('are all refused when the app has no key', function () {
        Exceptions::fake();
        config(['app.key' => '']);
        $store = Store::factory()->sellable()->create();
        $subscriber = NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona@example.com']);

        pressUnsubscribe([
            'store' => (string) $store->id,
            'email' => 'mona@example.com',
            'signature' => hash_hmac('sha256', "newsletter-unsubscribe\n{$store->id}\nmona@example.com", ''),
        ])->assertServerError();

        Exceptions::assertReported(MissingAppKeyException::class);
        expect($subscriber->refresh()->unsubscribed_at)->toBeNull();
    });
});

describe('US-NEWS-02 limits', function () {
    it('allows twenty presses an hour, which opening the page does not use up', function () {
        $this->freezeSecond();
        $link = unsubscribeLink(Store::factory()->sellable()->create(), 'mona@example.com');

        foreach (range(1, 21) as $visit) {
            openLink($link)->assertOk();
        }

        foreach (range(1, 20) as $press) {
            pressUnsubscribe($link)->assertOk();
        }

        $this->travel(59)->minutes();
        pressUnsubscribe($link)->assertTooManyRequests()->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        $this->travel(2)->minutes();
        pressUnsubscribe($link)->assertOk();
    });

    it('allows the page to be opened sixty times a minute', function () {
        $this->freezeSecond();
        $link = unsubscribeLink(Store::factory()->sellable()->create(), 'mona@example.com');

        foreach (range(1, 60) as $visit) {
            openLink($link)->assertOk();
        }

        openLink($link)->assertTooManyRequests()->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        pressUnsubscribe($link)->assertOk();
        $this->travel(61)->seconds();
        openLink($link)->assertOk();
    });
});
