<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Stores\Models\Store;
use Laravel\Sanctum\Sanctum;

/*
 * `GET /api/vendor/newsletter-subscribers` (US-NEWS-03, contracts/vendor.md §Newsletter
 * subscribers): the people on the store's list now, and what the demo seller may see of them.
 */

/**
 * @return list<string> the listed addresses, in order
 */
function listedSubscribers(string $query = ''): array
{
    return test()->getJson('/api/vendor/newsletter-subscribers'.$query)->assertOk()->json('data.*.email');
}

function sellingStoreOfDemoVendor(): Store
{
    $vendor = User::factory()->demo(DemoRole::Vendor)->create();

    return Store::factory()->sellable()->for($vendor, 'owner')->create();
}

describe('US-NEWS-03 the subscriber list', function () {
    it('lists the store\'s own people newest first, ten a page, with facts that no parameter changes', function () {
        $this->travelTo('2026-12-28 10:00:00');
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $newest = NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona@gmail.com', 'subscribed_at' => now()->subHour()]);
        foreach (range(2, 11) as $daysAgo) {
            NewsletterSubscriber::factory()->for($store)->create(['email' => "person{$daysAgo}@example.org", 'subscribed_at' => now()->subDays($daysAgo)]);
        }
        NewsletterSubscriber::factory()->for($store)->create(['unsubscribed_at' => now()]);
        NewsletterSubscriber::factory()->create();
        $facts = ['total_all' => 11, 'latest_at' => '2026-12-28T09:00:00+00:00', 'hides_people' => false];

        $first = $this->getJson('/api/vendor/newsletter-subscribers')
            ->assertOk()
            ->assertJsonCount(10, 'data')
            ->assertJsonPath('data.0', ['id' => $newest->id, 'email' => 'mona@gmail.com', 'subscribed_at' => '2026-12-28T09:00:00+00:00']);
        expect($first->json('meta'))->toMatchArray([...$facts, 'total' => 11, 'per_page' => 10, 'last_page' => 2]);

        $second = $this->getJson('/api/vendor/newsletter-subscribers?page=2&q=person')->assertOk();
        expect($second->json('meta'))->toMatchArray([...$facts, 'total' => 10])
            ->and(listedSubscribers('?page=2'))->toBe(['person11@example.org'])
            ->and(listedSubscribers('?per_page=100'))->toHaveCount(11);
    });

    it('says when nobody is on the list', function () {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $response = $this->getJson('/api/vendor/newsletter-subscribers')->assertOk()->assertJsonPath('data', []);

        expect($response->json('meta'))->toMatchArray(['total' => 0, 'total_all' => 0, 'latest_at' => null, 'hides_people' => false]);
    });

    it('keeps two people of the same second on their own pages', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $subscribedAt = now()->subDay();
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'first@example.com', 'subscribed_at' => $subscribedAt]);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'second@example.com', 'subscribed_at' => $subscribedAt]);

        expect(listedSubscribers('?per_page=1'))->toBe(['second@example.com'])
            ->and(listedSubscribers('?per_page=1&page=2'))->toBe(['first@example.com']);
    });

    it('searches any part of the address, ignoring case, with no wildcards', function (string $search, array $found) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());

        foreach (['mona_h@example.com', 'monaxh@example.com', '100%@example.com', 'back\\slash@example.com'] as $age => $email) {
            NewsletterSubscriber::factory()->for($store)->create(['email' => $email, 'subscribed_at' => now()->subDays($age)]);
        }

        expect(listedSubscribers('?q='.urlencode($search)))->toBe($found);
    })->with([
        'capitals' => ['MONA', ['mona_h@example.com', 'monaxh@example.com']],
        'an underscore' => ['a_h', ['mona_h@example.com']],
        'a percent sign' => ['%', ['100%@example.com']],
        'a backslash' => ['\\', ['back\\slash@example.com']],
        'nothing' => ['', ['mona_h@example.com', 'monaxh@example.com', '100%@example.com', 'back\\slash@example.com']],
    ]);

    it('refuses a badly formed query', function (string $query, string $field) {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $this->getJson("/api/vendor/newsletter-subscribers?{$query}")
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor($field);
    })->with([
        'a long search' => ['q='.str_repeat('a', 101), 'q'],
        'a list to search' => ['q[]=a', 'q'],
        'a NUL character' => ['q=a%00b', 'q'],
        'bytes that are not text' => ['q=%FF%FE', 'q'],
        'page zero' => ['page=0', 'page'],
        'no rows a page' => ['per_page=0', 'per_page'],
        'too many rows a page' => ['per_page=101', 'per_page'],
    ]);

    it('lets a suspended store read its list and its file', function () {
        $store = actingAsSellerOf(Store::factory()->suspended()->create());
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona@example.com']);

        expect(listedSubscribers())->toBe(['mona@example.com']);
        $this->get('/api/vendor/newsletter-subscribers/export')->assertOk()->assertHeader('X-Subscriber-Count', '1');
    });

    it('is for sellers only', function (string $path) {
        $this->getJson($path)->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');

        Sanctum::actingAs(User::factory()->create());

        $this->getJson($path)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with(['/api/vendor/newsletter-subscribers', '/api/vendor/newsletter-subscribers/export']);
});

describe('FR-049 the demo seller\'s subscribers', function () {
    it('sees only `@example.com` addresses, whatever account typed them', function () {
        $store = actingAsSellerOf(sellingStoreOfDemoVendor());
        $emails = [
            'sample@example.com' => null,
            'omar@gmail.com' => null,
            'a@example.com.evil.com' => null,
            'b@sub.example.com' => null,
            'c@notexample.com' => User::factory()->demo()->create()->id,
        ];
        $age = 0;

        foreach ($emails as $email => $userId) {
            NewsletterSubscriber::factory()->for($store)->create(['email' => $email, 'user_id' => $userId, 'subscribed_at' => now()->subDays($age++)]);
        }

        expect(listedSubscribers())->toBe(['sample@example.com', 'o•••@•••', 'a•••@•••', 'b•••@•••', 'c•••@•••']);
        $this->getJson('/api/vendor/newsletter-subscribers')->assertJsonPath('meta.hides_people', true);
    });

    it('is told nobody is hidden when the whole list is visible', function () {
        $store = actingAsSellerOf(sellingStoreOfDemoVendor());
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'sample@example.com']);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'left@gmail.com', 'unsubscribed_at' => now()]);

        $this->getJson('/api/vendor/newsletter-subscribers')->assertOk()->assertJsonPath('meta.hides_people', false);
    });

    it('never finds a hidden address, nor counts it', function (string $search, array $found) {
        $store = actingAsSellerOf(sellingStoreOfDemoVendor());
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'sample@example.com']);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'omar@gmail.com']);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'omar@example.com.evil.com']);

        $this->getJson('/api/vendor/newsletter-subscribers?q='.urlencode($search))
            ->assertOk()
            ->assertJsonPath('data.*.email', $found)
            ->assertJsonPath('meta.total', count($found))
            ->assertJsonPath('meta.total_all', 3);
    })->with([
        'a hidden name' => ['omar', []],
        'a whole hidden address' => ['omar@gmail.com', []],
        'a hidden domain' => ['evil', []],
        'the sign every address has' => ['@', ['sample@example.com']],
    ]);
});
