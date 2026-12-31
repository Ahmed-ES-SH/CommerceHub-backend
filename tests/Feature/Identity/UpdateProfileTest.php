<?php

use App\Domain\Identity\Models\User;
use App\Mail\EmailCodeMail;
use App\Mail\ResetPasswordMail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

/*
 * PATCH /api/me (US-AUTH-05, FR-047, US-I18N-06): a new email or password needs the current password;
 * demo accounts may only change their name and language (US-DEMO-03).
 */

beforeEach(function () {
    config(['app.frontend_url' => 'https://shop.test', 'auth.timebox_duration' => 0]);
});

describe('US-AUTH-05 name', function () {
    it('changes the name without a password and touches nothing else', function () {
        Mail::fake();
        $user = User::factory()->create();
        $user->createToken('other device');

        onNewDevice($user)->patchJson('/api/me', ['name' => '  Ada Lovelace '])
            ->assertOk()
            ->assertJsonPath('data.name', 'Ada Lovelace')
            ->assertJsonPath('data.email', $user->email);

        expect($user->tokens()->count())->toBe(2)
            ->and($user->refresh()->name)->toBe('Ada Lovelace')
            ->and($user->email_verified_at)->not->toBeNull();
        Mail::assertNothingQueued();
    });

    it('rejects an empty or too long name with 422', function (string $name) {
        onNewDevice(User::factory()->create())->patchJson('/api/me', ['name' => $name])
            ->assertStatus(422)
            ->assertJsonValidationErrors('name');
    })->with(['empty' => '', '121 characters' => str_repeat('a', 121)]);
});

describe('US-I18N-06 language', function () {
    it('changes it alone, without a password', function () {
        $user = User::factory()->create();

        onNewDevice($user)->patchJson('/api/me', ['locale' => 'ar'])->assertOk()->assertJsonPath('data.locale', 'ar');

        expect($user->refresh()->locale)->toBe('ar');
    });

    it('changes it together with a name, whatever the language of the page', function () {
        $user = User::factory()->create();

        onNewDevice($user)->patchJson('/api/me', ['name' => 'Mona', 'locale' => 'ar'], ['Accept-Language' => 'en'])->assertOk();

        expect($user->refresh()->only('name', 'locale'))->toBe(['name' => 'Mona', 'locale' => 'ar']);
    });

    it('rejects anything but en and ar with 422 and changes nothing', function (?string $locale) {
        $user = User::factory()->create(['name' => 'Ada']);

        onNewDevice($user)->patchJson('/api/me', ['name' => 'Grace', 'locale' => $locale])
            ->assertStatus(422)
            ->assertJsonValidationErrors('locale');

        expect($user->refresh()->only('name', 'locale'))->toBe(['name' => 'Ada', 'locale' => 'en']);
    })->with(['another language' => 'fr', 'no value' => null]);
});

describe('US-AUTH-05 email', function () {
    it('changes the sign-in address, unconfirms it, emails it a code and keeps every device signed in', function () {
        Mail::fake();
        $user = User::factory()->create();
        $user->createToken('other device');

        onNewDevice($user)->patchJson('/api/me', ['email' => ' New@Example.com ', 'current_password' => 'password'], ['Accept-Language' => 'ar'])
            ->assertOk()
            ->assertJsonPath('data.email', 'new@example.com')
            ->assertJsonPath('data.email_verified_at', null);

        expect($user->tokens()->count())->toBe(2);
        Mail::assertQueued(EmailCodeMail::class, fn (EmailCodeMail $mail) => $mail->hasTo('new@example.com') && $mail->locale === 'ar');
        $this->postJson('/api/auth/login', ['email' => 'new@example.com', 'password' => 'password'])->assertOk();
    });

    it('saves the new address when its code cannot be queued', function () {
        config(['queue.default' => 'redis', 'database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => 1]);
        $user = User::factory()->create();

        onNewDevice($user)->patchJson('/api/me', ['email' => 'new@example.com', 'current_password' => 'password'])->assertOk();

        expect($user->refresh()->email)->toBe('new@example.com');
    });

    it('treats the current address as no change: no password, no code, still confirmed', function () {
        Mail::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);

        onNewDevice($user)->patchJson('/api/me', ['email' => 'ADA@example.com'])->assertOk();

        expect($user->refresh()->email_verified_at)->not->toBeNull();
        Mail::assertNothingQueued();
    });

    it('answers 422 on email and logs nothing when another account takes the address first', function () {
        $user = User::factory()->create();
        $logs = captureLogs();
        User::updating(function (): void {
            User::withoutEvents(fn () => User::factory()->create(['email' => 'new@example.com']));
        });

        onNewDevice($user)->patchJson('/api/me', ['email' => 'new@example.com', 'current_password' => 'password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        expect($logs)->toBeEmpty();
    });

    it('rejects an address that is malformed or taken with 422', function (string $email) {
        User::factory()->create(['email' => 'taken@example.com']);

        onNewDevice(User::factory()->create())->patchJson('/api/me', ['email' => $email, 'current_password' => 'password'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');
    })->with(['malformed' => 'not-an-email', 'taken, in capitals' => 'Taken@Example.com']);
});

describe('US-AUTH-05 password', function () {
    it('changes the password, signs out the other devices and keeps this one', function () {
        Mail::fake();
        $user = User::factory()->create();
        $thisDevice = $user->createToken('this device')->plainTextToken;
        $otherDevice = $user->createToken('other device')->plainTextToken;

        withDeviceToken($thisDevice)->patchJson('/api/me', [
            'password' => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
            'current_password' => 'password',
        ])->assertOk();

        withDeviceToken($otherDevice)->getJson('/api/me')->assertStatus(401);
        withDeviceToken($thisDevice)->getJson('/api/me')->assertOk();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'a-brand-new-password'])->assertOk();
        Mail::assertNothingQueued();
    });

    it('rejects a password that is too short, not confirmed or unchanged with 422', function (string $password, string $confirmation) {
        onNewDevice(User::factory()->create())->patchJson('/api/me', [
            'password' => $password,
            'password_confirmation' => $confirmation,
            'current_password' => 'password',
        ])->assertStatus(422)->assertJsonValidationErrors('password')->assertJsonMissingValidationErrors('current_password');
    })->with([
        '7 characters' => ['seven77', 'seven77'],
        'not confirmed' => ['long-enough', 'something-else'],
        'same as the current one' => ['password', 'password'],
        'NUL character' => ["long-enough\0", "long-enough\0"],
    ]);
});

describe('FR-047 current password', function () {
    it('rejects a new email or password without the right current password, with 422', function (array $change, array $currentPassword) {
        $user = User::factory()->create(['email' => 'ada@example.com']);

        onNewDevice($user)->patchJson('/api/me', [...$change, ...$currentPassword])
            ->assertStatus(422)
            ->assertJsonValidationErrors('current_password');

        expect($user->refresh()->email)->toBe('ada@example.com')
            ->and(Hash::check('password', $user->password))->toBeTrue();
    })->with([
        'email' => [['email' => 'new@example.com']],
        'password' => [['password' => 'long-enough', 'password_confirmation' => 'long-enough']],
    ])->with([
        'missing' => [[]],
        'wrong' => [['current_password' => 'not-my-password']],
        'right, then a NUL character' => [['current_password' => "password\0anything"]],
    ]);

    it('saves all fields or none', function () {
        $user = User::factory()->create(['name' => 'Ada', 'email' => 'ada@example.com']);

        onNewDevice($user)->patchJson('/api/me', ['name' => 'Grace', 'email' => 'grace@example.com', 'current_password' => 'wrong'])->assertStatus(422);
        expect($user->refresh()->only('name', 'email'))->toBe(['name' => 'Ada', 'email' => 'ada@example.com']);

        onNewDevice($user)->patchJson('/api/me', ['name' => 'Grace', 'email' => 'grace@example.com', 'current_password' => 'password'])->assertOk();
        expect($user->refresh()->only('name', 'email'))->toBe(['name' => 'Grace', 'email' => 'grace@example.com']);
    });

    it('deletes an open reset link when the email or the password changes', function (array $change) {
        Mail::fake();
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
        $token = Mail::queued(ResetPasswordMail::class)->sole()->token;

        onNewDevice($user)->patchJson('/api/me', [...$change, 'current_password' => 'password'])->assertOk();

        expect(DB::table('password_reset_tokens')->count())->toBe(0);
        $this->postJson('/api/auth/reset-password', [
            'email' => $user->refresh()->email, 'token' => $token, 'password' => 'from-old-link', 'password_confirmation' => 'from-old-link',
        ])->assertStatus(422)->assertJsonValidationErrors('token');
    })->with([
        'email' => [['email' => 'new@example.com']],
        'password' => [['password' => 'long-enough', 'password_confirmation' => 'long-enough']],
    ]);

    it('allows 5 tries a minute for an email or password, and leaves name changes free', function () {
        $user = User::factory()->create();
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            onNewDevice($user)->patchJson('/api/me', ['email' => 'new@example.com', 'current_password' => "guess-{$attempt}"])->assertStatus(422);
        }

        onNewDevice($user)->patchJson('/api/me', ['email' => 'new@example.com', 'current_password' => 'password'])
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After');
        onNewDevice($user)->patchJson('/api/me', ['name' => 'Ada'])->assertOk();
    });

    it('allows 20 tries an hour', function () {
        $user = User::factory()->create();
        for ($attempt = 1; $attempt <= 20; $attempt++) {
            onNewDevice($user)->patchJson('/api/me', ['password' => 'x'])->assertStatus(422);
            $this->travel(13)->seconds();
        }

        onNewDevice($user)->patchJson('/api/me', ['password' => 'x'])->assertStatus(429);
    });
});

describe('US-DEMO-03 demo accounts', function () {
    it('returns 403 DEMO_RESTRICTED for a new email or password, before checking the current password', function (array $change) {
        $user = User::factory()->create();
        $user->forceFill(['is_demo' => true])->save();

        onNewDevice($user)->patchJson('/api/me', [...$change, 'name' => 'Changed', 'current_password' => 'wrong'])
            ->assertStatus(403)
            ->assertJsonPath('code', 'DEMO_RESTRICTED');

        expect($user->refresh()->name)->not->toBe('Changed');
    })->with([
        'email' => [['email' => 'new@example.com']],
        'password' => [['password' => 'long-enough', 'password_confirmation' => 'long-enough']],
    ]);

    it('lets a demo user change the name and language, also with the unchanged email', function () {
        $user = User::factory()->create();
        $user->forceFill(['is_demo' => true])->save();

        onNewDevice($user)->patchJson('/api/me', ['name' => 'Visitor', 'locale' => 'ar', 'email' => $user->email])
            ->assertOk()
            ->assertJsonPath('data.name', 'Visitor')
            ->assertJsonPath('data.locale', 'ar');
    });
});

it('requires a signed-in user', function () {
    $this->patchJson('/api/me', ['name' => 'Ada'])->assertStatus(401);
});
