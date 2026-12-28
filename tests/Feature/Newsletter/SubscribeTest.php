<?php

use App\Domain\Identity\Models\User;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Stores\Models\Store;
use Illuminate\Testing\TestResponse;

/*
 * `POST /api/stores/{slug}/newsletter` (US-NEWS-01, contracts/public.md §Newsletter): the same
 * answer for a new, a repeated and a returning address, and nothing saved for a bot.
 */

/**
 * The sign-up as the form sends it, with its hidden field left empty.
 *
 * @param  array<string, mixed>  $body
 */
function signUp(Store $store, array $body = []): TestResponse
{
    return test()->postJson("/api/stores/{$store->slug}/newsletter", ['email' => 'mona@example.com', 'consent' => true, 'website' => '', ...$body]);
}

describe('US-NEWS-01 signing up', function () {
    it('saves a new address trimmed and lower-cased', function () {
        $this->freezeSecond();
        $store = Store::factory()->sellable()->create();

        signUp($store, ['email' => "  Mona.Hassan@Example.COM \n"])
            ->assertAccepted()
            ->assertExactJson(['data' => ['status' => 'accepted']]);

        $subscriber = NewsletterSubscriber::query()->sole();
        expect($subscriber->only(['store_id', 'email', 'user_id', 'unsubscribed_at']))
            ->toBe(['store_id' => $store->id, 'email' => 'mona.hassan@example.com', 'user_id' => null, 'unsubscribed_at' => null])
            ->and($subscriber->subscribed_at->equalTo(now()))->toBeTrue();
    });

    it('gives someone already on the list the same answer and changes nothing', function () {
        $store = Store::factory()->sellable()->create();
        $subscriber = NewsletterSubscriber::factory()->for($store)->create(['email' => 'mona@example.com']);
        $before = $subscriber->fresh()->getAttributes();
        $this->travel(1)->days();
        onNewDevice(User::factory()->create());

        signUp($store, ['email' => 'MONA@example.com'])->assertAccepted()->assertExactJson(['data' => ['status' => 'accepted']]);

        expect(NewsletterSubscriber::query()->sole()->getAttributes())->toBe($before);
    });

    it('brings back someone who left, with a new date and whoever signs up now', function (bool $isSignedIn) {
        $store = Store::factory()->sellable()->create();
        NewsletterSubscriber::factory()->for($store)->create([
            'email' => 'mona@example.com',
            'user_id' => User::factory(),
            'subscribed_at' => now()->subYear(),
            'unsubscribed_at' => now()->subMonth(),
        ]);
        $this->freezeSecond();
        $shopper = $isSignedIn ? User::factory()->create() : null;

        if ($shopper !== null) {
            onNewDevice($shopper);
        }

        signUp($store)->assertAccepted()->assertExactJson(['data' => ['status' => 'accepted']]);

        $subscriber = NewsletterSubscriber::query()->sole();
        expect($subscriber->user_id)->toBe($shopper?->id)
            ->and($subscriber->unsubscribed_at)->toBeNull()
            ->and($subscriber->subscribed_at->equalTo(now()))->toBeTrue();
    })->with(['a guest' => [false], 'a signed-in shopper' => [true]]);

    it('records the signed-in shopper with the address they typed', function () {
        $shopper = User::factory()->create(['email' => 'account@example.com']);
        onNewDevice($shopper);

        signUp(Store::factory()->sellable()->create(), ['email' => 'typed@example.com'])->assertAccepted();

        expect(NewsletterSubscriber::query()->sole()->only(['email', 'user_id']))
            ->toBe(['email' => 'typed@example.com', 'user_id' => $shopper->id]);
    });

    it('treats a session that has ended as a guest', function (Closure $token) {
        withDeviceToken($token(User::factory()->create()));

        signUp(Store::factory()->sellable()->create())->assertAccepted();

        expect(NewsletterSubscriber::query()->sole()->user_id)->toBeNull();
    })->with([
        'signed out' => [function (User $user): string {
            $token = $user->createToken('bff');
            $token->accessToken->delete();

            return $token->plainTextToken;
        }],
        'expired' => [fn (User $user): string => $user->createToken('bff', expiresAt: now()->subMinute())->plainTextToken],
        'unknown' => [fn (): string => '1|not-a-token'],
    ]);

    it('saves a non-Latin address as it is lower-cased', function (string $typed, string $saved) {
        signUp(Store::factory()->sellable()->create(), ['email' => $typed])->assertAccepted();

        expect(NewsletterSubscriber::query()->sole()->email)->toBe($saved);
    })->with([
        'Arabic' => ['منى@مثال.مصر', 'منى@مثال.مصر'],
        'Greek, with a final sigma' => ['ΟΔΟΣ@example.com', 'οδος@example.com'],
        'Turkish dotted capitals, which grow' => ['İNCİ@example.com', "i\u{0307}nci\u{0307}@example.com"],
        'Cherokee' => ['Ꭰ@example.com', 'ꭰ@example.com'],
    ]);

    it('refuses an address it cannot take', function (mixed $email) {
        signUp(Store::factory()->sellable()->create(), ['email' => $email])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrorFor('email');

        expect(NewsletterSubscriber::query()->count())->toBe(0);
    })->with([
        'none' => [null],
        'not an address' => ['mona'],
        'a list' => [['mona@example.com']],
        'longer than the column' => [str_repeat('a', 64).'@'.str_repeat(str_repeat('b', 60).'.', 3).'example.com'],
        // The rest pass `email:rfc`.
        'a space inside quotes' => ['"mona hassan"@example.com'],
        'a space inside a comment' => ['mona(the best)@example.com'],
        'a folded line' => ["\"mona\r\n hassan\"@example.com"],
        'a line separator' => ["mona\u{2028}hassan@example.com"],
        'a no-break space' => ["mona\u{00A0}hassan@example.com"],
        'an ideographic space' => ["mona\u{3000}hassan@example.com"],
        'a NUL character' => ["\"mona\\\0\"@example.com"],
    ]);

    it('refuses a sign-up without consent', function (array $body) {
        $store = Store::factory()->sellable()->create();

        $this->postJson("/api/stores/{$store->slug}/newsletter", ['email' => 'mona@example.com', ...$body])
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('consent');

        expect(NewsletterSubscriber::query()->count())->toBe(0);
    })->with(['not sent' => [[]], 'false' => [['consent' => false]]]);

    it('saves a sign-up that leaves the hidden field out', function () {
        $store = Store::factory()->sellable()->create();

        $this->postJson("/api/stores/{$store->slug}/newsletter", ['email' => 'mona@example.com', 'consent' => true])->assertAccepted();

        expect(NewsletterSubscriber::query()->count())->toBe(1);
    });

    it('gives a filled hidden field the same answer and saves nothing', function (mixed $website) {
        signUp(Store::factory()->sellable()->create(), ['website' => $website])
            ->assertAccepted()
            ->assertExactJson(['data' => ['status' => 'accepted']]);

        expect(NewsletterSubscriber::query()->count())->toBe(0);
    })->with(['text' => ['https://spam.test'], 'a number' => [0], 'a list' => [['x']], 'an empty list' => [[]]]);

    it('takes no sign-up for a store that cannot sell, a bot\'s neither', function (string $state, string $website) {
        signUp(Store::factory()->{$state}()->create(), ['website' => $website])
            ->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE');

        expect(NewsletterSubscriber::query()->count())->toBe(0);
    })->with([
        'pending' => ['pending', ''],
        'rejected' => ['rejected', ''],
        'suspended' => ['suspended', ''],
        'suspended, asked by a bot' => ['suspended', 'https://spam.test'],
    ]);

    it('checks the form before the store', function () {
        signUp(Store::factory()->suspended()->create(), ['email' => 'mona'])
            ->assertUnprocessable()
            ->assertJsonValidationErrorFor('email');
    });

    it('answers 404 NOT_FOUND for a store that does not exist', function () {
        signUp(Store::factory()->make(['slug' => 'nobody']))->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');
    });

    it('allows one visitor five a minute and twenty an hour', function () {
        $this->freezeSecond();
        $store = Store::factory()->sellable()->create();
        $fiveSignUps = function () use ($store): void {
            foreach (range(1, 5) as $attempt) {
                signUp($store)->assertAccepted();
            }
        };

        $fiveSignUps();
        signUp($store)->assertTooManyRequests()->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9']);
        signUp($store)->assertAccepted();
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

        foreach (range(2, 4) as $minute) {
            $this->travel(61)->seconds();
            $fiveSignUps();
        }

        $this->travel(61)->seconds();
        signUp($store)->assertTooManyRequests();
    });
});
