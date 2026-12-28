<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Newsletter\Support\UnsubscribeSignature;
use App\Domain\Stores\Models\Store;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/vendor/newsletter-subscribers/export` (US-NEWS-03, contracts/vendor.md §The export): the
 * bytes of the file, its headers and the link it gives each person.
 */

function exportSubscribers(): TestResponse
{
    return test()->get('/api/vendor/newsletter-subscribers/export')->assertOk();
}

/**
 * The link as the file must write it for this address.
 */
function exportedLink(Store $store, string $email): string
{
    return "https://shop.test/unsubscribe?store={$store->id}&email=".urlencode($email).'&signature='.UnsubscribeSignature::sign($store->id, $email);
}

/**
 * @return list<list<string>> the file's rows after the byte order mark, the header first
 */
function exportedRows(TestResponse $response): array
{
    $lines = explode("\r\n", rtrim(substr($response->getContent(), strlen("\u{FEFF}")), "\r\n"));

    return array_map(fn (string $line): array => str_getcsv($line, escape: ''), $lines);
}

describe('US-NEWS-03 the export', function () {
    it('writes the store\'s own people, newest first, with a link for each', function () {
        $this->travelTo('2026-12-28 10:11:28');
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'older@example.org', 'subscribed_at' => now()->subDay()]);
        NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona+news@gmail.com']);
        NewsletterSubscriber::factory()->for($store)->create(['unsubscribed_at' => now()]);
        NewsletterSubscriber::factory()->create();
        $file = "\u{FEFF}email,subscribed_at,unsubscribe_url\r\n"
            .'mona+news@gmail.com,2026-12-28T10:11:28Z,'.exportedLink($store, 'mona+news@gmail.com')."\r\n"
            .'older@example.org,2026-12-27T10:11:28Z,'.exportedLink($store, 'older@example.org')."\r\n";

        $response = exportSubscribers()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('Content-Length', (string) strlen($file))
            ->assertHeader('X-Subscriber-Count', '2')
            ->assertHeader('Cache-Control', 'no-store, private');

        expect($response->getContent())->toBe($file);
    });

    it('is only the header for an empty list', function () {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $response = exportSubscribers()->assertHeader('X-Subscriber-Count', '0');

        expect($response->getContent())->toBe("\u{FEFF}email,subscribed_at,unsubscribe_url\r\n");
    });

    it('writes an address so that a spreadsheet reads it as text in one cell', function (string $email, string $written) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        NewsletterSubscriber::factory()->for($store)->create(['email' => $email]);

        expect(exportSubscribers()->getContent())->toContain("\r\n{$written},");
    })->with([
        'an equals sign' => ['=1+1@example.com', "'=1+1@example.com"],
        'a plus sign' => ['+1@example.com', "'+1@example.com"],
        'a minus sign' => ['-1@example.com', "'-1@example.com"],
        'an at sign' => ['@sum@example.com', "'@sum@example.com"],
        'a tab' => ["\tx@example.com", "\"'\tx@example.com\""],
        'a carriage return' => ["\rx@example.com", "\"'\rx@example.com\""],
        'a comma' => ['"a,b"@example.com', '"""a,b""@example.com"'],
        'a quote after a backslash' => ['"a\\"b"@example.com', '"""a\\""b""@example.com"'],
    ]);

    it('gives links that open and unsubscribe', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $subscriber = NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona+a&b=c@example.com']);
        parse_str(parse_url(exportedRows(exportSubscribers())[1][2], PHP_URL_QUERY), $link);

        $this->getJson('/api/newsletter/unsubscribe?'.http_build_query($link))
            ->assertOk()
            ->assertJsonPath('data.email', 'mona+a&b=c@example.com')
            ->assertJsonPath('data.store.card.id', $store->id);
        $this->postJson('/api/newsletter/unsubscribe', $link)->assertOk();

        expect($subscriber->refresh()->unsubscribed_at)->not->toBeNull()
            ->and(exportedRows(exportSubscribers()))->toHaveCount(1);
    });

    it('hides real addresses from the demo seller and gives them no link', function () {
        $this->travelTo('2026-12-28 10:11:28');
        $vendor = User::factory()->demo(DemoRole::Vendor)->create();
        $store = actingAsSellerOf(Store::factory()->sellable()->for($vendor, 'owner')->create());
        foreach (['sample@example.com', 'omar@gmail.com', '=omar@gmail.com'] as $age => $email) {
            NewsletterSubscriber::factory()->for($store)->create(['email' => $email, 'subscribed_at' => now()->subDays($age)]);
        }
        $file = "\u{FEFF}email,subscribed_at,unsubscribe_url\r\n"
            .'sample@example.com,2026-12-28T10:11:28Z,'.exportedLink($store, 'sample@example.com')."\r\n"
            ."o•••@•••,2026-12-27T10:11:28Z,\r\n"
            ."'=•••@•••,2026-12-26T10:11:28Z,\r\n";

        $response = exportSubscribers()
            ->assertHeader('Content-Length', (string) strlen($file))
            ->assertHeader('X-Subscriber-Count', '3');

        expect($response->getContent())->toBe($file);
    });
});
