<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/*
 * Token authentication behind the BFF (US-AUTH-01, US-AUTH-02, research R3). The BFF keeps the
 * token server-side; the API only issues, checks and revokes it.
 */

/**
 * Sends a request with a bearer token through a fresh guard, as a separate HTTP request would.
 */
function withToken(string $token): TestCase
{
    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', "Bearer {$token}");
}

describe('US-AUTH-01 register', function () {
    it('creates the account and returns a 7-day token with the Me payload', function () {
        Date::setTestNow('2026-12-09 12:00:00');

        $response = $this->postJson('/api/auth/register', [
            'name' => 'Ada Lovelace',
            'email' => '  Ada@Example.COM ',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.expires_at', '2026-12-16T12:00:00.000000Z')
            ->assertJsonPath('data.user.email', 'ada@example.com')
            ->assertJsonPath('data.user.email_verified_at', null)
            ->assertJsonPath('data.user.store', null);

        withToken($response->json('data.token'))->getJson('/api/me')->assertOk();
    });

    it('rejects an email that is already registered, whatever its case', function () {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson('/api/auth/register', [
            'name' => 'Ada',
            'email' => 'ADA@example.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertStatus(422)->assertJsonValidationErrors('email');
    });

    it('saves the language of the page as the language of the account', function (string $acceptLanguage, string $locale) {
        $this->postJson('/api/auth/register', [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ], ['Accept-Language' => $acceptLanguage])->assertCreated()->assertJsonPath('data.user.locale', $locale);

        expect(User::query()->sole()->locale)->toBe($locale);
    })->with([
        'English' => ['en', 'en'],
        'Arabic' => ['ar', 'ar'],
        'an unsupported one falls back to English' => ['fr', 'en'],
    ]);
});

describe('US-AUTH-01 two requests at once', function () {
    it('refuses a login whose password is replaced while it is being checked', function () {
        $user = User::factory()->create();
        User::retrieved(function (User $retrieved): void {
            DB::table('users')->where('id', $retrieved->id)->update(['password' => Hash::make('set-by-a-reset')]);
        });

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertStatus(422)
            ->assertJsonPath('errors.email', [__('auth.failed')]);

        expect($user->tokens()->count())->toBe(0);
    });

    it('answers 422 on email and logs nothing when another registration takes the address first', function () {
        $logs = captureLogs();
        User::creating(function (): void {
            User::withoutEvents(fn () => User::factory()->create(['email' => 'ada@example.com']));
        });

        $this->postJson('/api/auth/register', [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => 'correct-horse-battery',
            'password_confirmation' => 'correct-horse-battery',
        ])->assertStatus(422)->assertJsonPath('errors.email', ['The email has already been taken.']);

        expect($logs)->toBeEmpty();
    });
});

describe('NUL characters, which bcrypt refuses or cuts the password at', function () {
    it('rejects one in a new password with 422', function () {
        $this->postJson('/api/auth/register', [
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'password' => "correct-horse\0battery",
            'password_confirmation' => "correct-horse\0battery",
        ])->assertStatus(422)->assertJsonValidationErrors('password');
    });

    it('does not log in with the right password followed by one', function () {
        $user = User::factory()->create();

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => "password\0anything"])->assertStatus(422);
    });
});

describe('US-AUTH-01 login and logout', function () {
    it('logs in with a case-insensitive email', function () {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson('/api/auth/login', ['email' => 'Ada@Example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'expires_at', 'user' => ['id', 'email']]]);
    });

    it('keeps the saved language when signing in and reading from a page in another one', function () {
        User::factory()->create(['email' => 'ada@example.com', 'locale' => 'ar']);
        $this->withHeader('Accept-Language', 'en');

        $token = $this->postJson('/api/auth/login', ['email' => 'ada@example.com', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.user.locale', 'ar')
            ->json('data.token');

        withToken($token)->getJson('/api/me')->assertOk()->assertJsonPath('data.locale', 'ar');
    });

    it('answers a wrong password with the same generic message as an unknown email', function (string $email) {
        User::factory()->create(['email' => 'ada@example.com']);

        $this->postJson('/api/auth/login', ['email' => $email, 'password' => 'wrong-password'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.email', ['These credentials do not match our records.']);
    })->with(['known email' => 'ada@example.com', 'unknown email' => 'nobody@example.com']);

    it('logout deletes only the current token, which then gets 401', function () {
        $user = User::factory()->create();
        $currentToken = $user->createToken('bff')->plainTextToken;
        $otherToken = $user->createToken('bff')->plainTextToken;

        withToken($currentToken)->postJson('/api/auth/logout')->assertNoContent();

        withToken($currentToken)->getJson('/api/me')->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
        withToken($otherToken)->getJson('/api/me')->assertOk();
    });

    it('rejects an expired token with 401', function () {
        $token = User::factory()->create()->createToken('bff', ['*'], now()->subMinute())->plainTextToken;

        withToken($token)->getJson('/api/me')->assertStatus(401);
    });
});

describe('US-AUTH-02 me', function () {
    it('returns the Me shape with the owned store summary', function () {
        $this->travelTo('2026-12-09 12:00:00');
        $store = Store::factory()->sellable()->create();

        $this->actingAs($store->owner)
            ->getJson('/api/me')
            ->assertOk()
            ->assertExactJson(['data' => [
                'id' => $store->owner->id,
                'name' => $store->owner->name,
                'email' => $store->owner->email,
                'email_verified_at' => '2026-12-09T12:00:00+00:00',
                'locale' => 'en',
                'is_platform_admin' => false,
                'is_demo' => false,
                'demo_role' => null,
                'store' => [
                    'id' => $store->id,
                    'slug' => $store->slug,
                    'name' => $store->name,
                    'status' => 'active',
                    'can_sell' => true,
                    'rejection_reason' => null,
                    'status_reason' => null,
                ],
            ]]);
    });

    it('gives the reason of a rejected or suspended store', function (string $state, string $reason) {
        $store = Store::factory()->{$state}()->create(['rejection_reason' => 'Add a description.']);
        StoreStatusChange::factory()->for($store)->create([
            'from_status' => 'active', 'to_status' => 'suspended', 'reason' => 'Orders were not shipped.',
        ]);

        $this->actingAs($store->owner)
            ->getJson('/api/me')
            ->assertOk()
            ->assertJsonPath('data.store.status_reason', $reason);
    })->with([
        'rejected' => ['rejected', 'Add a description.'],
        'suspended' => ['suspended', 'Orders were not shipped.'],
    ]);

    it('does not read the status history unless the store is suspended', function (string $state) {
        $store = Store::factory()->{$state}()->create();
        DB::enableQueryLog();

        $this->actingAs($store->owner)->getJson('/api/me')->assertOk();

        expect(array_column(DB::getQueryLog(), 'query'))->each->not->toContain('store_status_history');
    })->with(['pending', 'active', 'rejected']);
});
