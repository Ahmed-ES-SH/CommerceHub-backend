<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Jobs\SendPasswordResetLink;
use App\Domain\Identity\Models\User;
use App\Mail\ResetPasswordMail;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

/*
 * Forgotten passwords (US-AUTH-04, FR-046, research R23): the answer never shows whether an address
 * has an account, and the emailed link works once, for 30 minutes.
 */

beforeEach(function () {
    config(['app.frontend_url' => 'https://shop.test', 'auth.timebox_duration' => 0]);
});

/**
 * Asks for a link and returns the token that was emailed.
 */
function requestResetToken(User $user): string
{
    Mail::fake();
    test()->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);

    return Mail::queued(ResetPasswordMail::class)->sole()->token;
}

/**
 * @return array<string, string>
 */
function resetPayload(string $email, string $token, string $password = 'a-brand-new-password'): array
{
    return ['email' => $email, 'token' => $token, 'password' => $password, 'password_confirmation' => $password];
}

describe('US-AUTH-04 forgot password', function () {
    it('gives known, unknown and demo addresses the same 202, without looking any of them up', function () {
        Queue::fake();
        User::factory()->create(['email' => 'known@example.com']);
        User::factory()->create(['email' => 'demo@example.com'])->forceFill(['is_demo' => true, 'demo_role' => DemoRole::Customer])->save();
        DB::enableQueryLog();

        foreach (['known@example.com', 'unknown@example.com', 'demo@example.com'] as $email) {
            $this->postJson('/api/auth/forgot-password', ['email' => $email])
                ->assertStatus(202)
                ->assertExactJson(['data' => ['status' => 'accepted']]);
        }

        expect(DB::getQueryLog())->toBe([]);
        Queue::assertPushed(SendPasswordResetLink::class, 3);
    });

    it('emails a link only to a real account', function (string $email, int $emails) {
        Mail::fake();
        User::factory()->create(['email' => 'known@example.com']);
        User::factory()->create(['email' => 'demo@example.com'])->forceFill(['is_demo' => true])->save();

        $this->postJson('/api/auth/forgot-password', ['email' => $email])->assertStatus(202);

        Mail::assertQueuedCount($emails);
    })->with([
        'known, typed in capitals' => [' Known@Example.com ', 1],
        'unknown' => ['unknown@example.com', 0],
        'demo' => ['demo@example.com', 0],
    ]);

    it('rejects something that is not an email address with 422', function () {
        $this->postJson('/api/auth/forgot-password', ['email' => 'not-an-email'])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('email');
    });

    it('sends one link a minute to an address and answers 202 all the same', function () {
        Mail::fake();
        $user = User::factory()->create();

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
        Mail::assertQueuedCount(1);

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
        Mail::assertQueuedCount(2);
    });

    it('still sends the link on the retry after a failure, past the one-a-minute limit', function () {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
        $mailManager = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('queue down'));
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);
        Mail::swap($mailManager);
        Mail::fake();

        $this->travelTo(Date::createFromTimestamp(DB::table('jobs')->sole()->available_at));
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        Mail::assertQueued(ResetPasswordMail::class, fn (ResetPasswordMail $mail) => $mail->hasTo($user->email));
    });

    it('leaves the email to the other job when two requests for one address run at once', function () {
        Mail::fake();
        $logs = captureLogs();
        $user = User::factory()->create();
        DB::connection()->beforeExecuting(function (string $query) use ($user): void {
            if (str_starts_with($query, 'insert into "password_reset_tokens"')) {
                DB::statement('INSERT INTO password_reset_tokens (email, token) VALUES (?, ?)', [$user->email, 'from-the-other-job']);
            }
        });

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);

        Mail::assertNothingQueued();
        expect($logs)->toBeEmpty();
    });

    it('lets every other database failure fail the job, so that it is tried again', function () {
        $user = User::factory()->create();
        DB::statement('ALTER TABLE password_reset_tokens RENAME COLUMN token TO renamed');

        expect(fn () => (new SendPasswordResetLink($user->email, 'en'))->handle())->toThrow(QueryException::class);
    });

    it('links to FRONTEND_URL in the language of the page, never to a host the request names', function (?string $acceptLanguage, string $locale, string $subject, string $direction) {
        config(['app.frontend_url' => 'https://shop.test/']);
        User::factory()->create(['email' => 'mona+shop@example.com']);

        $this->postJson('/api/auth/forgot-password', ['email' => 'mona+shop@example.com'], [
            'Accept-Language' => $acceptLanguage,
            'Host' => 'evil.test',
            'Origin' => 'https://evil.test',
            'X-Forwarded-Host' => 'evil.test',
        ])->assertStatus(202);

        $message = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        expect($message->getSubject())->toBe($subject)
            ->and($message->getTextBody())->toMatch("#https://shop\.test/{$locale}/reset-password\?email=mona%2Bshop%40example\.com&token=[0-9a-f]{64}\s#")
            ->and($message->getTextBody())->not->toContain('evil.test')
            ->and($message->getHtmlBody())->toContain("href=\"https://shop.test/{$locale}/reset-password?email=", "dir=\"{$direction}\"")
            ->and($message->getHtmlBody())->not->toContain('evil.test');
    })->with([
        'English' => ['en', 'en', 'Set a new password for CommerceHub', 'ltr'],
        'Arabic' => ['ar', 'ar', 'عيّن كلمة مرور جديدة لحسابك في CommerceHub', 'rtl'],
        'regional Arabic' => ['ar-EG,ar;q=0.9,en;q=0.5', 'ar', 'عيّن كلمة مرور جديدة لحسابك في CommerceHub', 'rtl'],
        'another language falls back to English' => ['fr', 'en', 'Set a new password for CommerceHub', 'ltr'],
        'no language falls back to English' => [null, 'en', 'Set a new password for CommerceHub', 'ltr'],
    ]);

    it('fails the email loudly when FRONTEND_URL is not set', function () {
        config(['app.frontend_url' => null]);

        expect(fn () => (new ResetPasswordMail('ada@example.com', 'secret-token'))->render())
            ->toThrow(RuntimeException::class, 'FRONTEND_URL');
    });

    it('keeps the address and the token unreadable in the queue', function () {
        config(['queue.default' => 'database']);
        $user = User::factory()->create(['email' => 'ada@example.com']);
        $queuedCommand = fn (): string => json_decode(DB::table('jobs')->sole()->payload)->data->command;

        $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
        expect($queuedCommand())->not->toContain('ada@example.com')
            ->and(Crypt::decrypt($queuedCommand(), false))->toContain('ada@example.com');

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);
        expect($queuedCommand())->not->toContain('ResetPasswordMail')
            ->and(Crypt::decrypt($queuedCommand(), false))->toContain('ResetPasswordMail');
    });
});

describe('US-AUTH-04 reset password', function () {
    it('sets the password, signs out every device and lets the new password in', function () {
        $user = User::factory()->unverified()->create();
        $otherUser = User::factory()->create();
        $user->createToken('phone');
        $user->createToken('laptop');
        $otherUser->createToken('phone');
        $token = requestResetToken($user);

        $this->postJson('/api/auth/reset-password', resetPayload($user->email, $token))->assertNoContent();

        expect($user->tokens()->count())->toBe(0)
            ->and($otherUser->tokens()->count())->toBe(1)
            ->and($user->refresh()->email_verified_at)->toBeNull();
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'a-brand-new-password'])->assertOk();
    });

    it('works once', function () {
        $user = User::factory()->create();
        $token = requestResetToken($user);
        $this->postJson('/api/auth/reset-password', resetPayload($user->email, $token))->assertNoContent();

        $this->postJson('/api/auth/reset-password', resetPayload($user->email, $token, 'another-password'))
            ->assertStatus(422)
            ->assertJsonValidationErrors('token');

        expect(Hash::check('a-brand-new-password', $user->refresh()->password))->toBeTrue();
    });

    it('works for 30 minutes', function (int $minutes, int $status) {
        $user = User::factory()->create();
        $token = requestResetToken($user);

        $this->travel($minutes)->minutes();

        $this->postJson('/api/auth/reset-password', resetPayload($user->email, $token))->assertStatus($status);
    })->with(['after 29 minutes' => [29, 204], 'after 31 minutes' => [31, 422]]);

    it('gives every dead link the same 422 on token', function (Closure $payload) {
        $user = User::factory()->create(['email' => 'ada@example.com']);
        User::factory()->create(['email' => 'other@example.com']);
        $token = requestResetToken($user);

        $this->postJson('/api/auth/reset-password', $payload($token))
            ->assertStatus(422)
            ->assertExactJson([
                'code' => 'VALIDATION_FAILED',
                'message' => 'This password reset link is invalid or has expired.',
                'errors' => ['token' => ['This password reset link is invalid or has expired.']],
            ]);

        expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
    })->with([
        'wrong token' => [fn (string $token) => resetPayload('ada@example.com', 'wrong')],
        "another account's address" => [fn (string $token) => resetPayload('other@example.com', $token)],
        'unknown address' => [fn (string $token) => resetPayload('nobody@example.com', $token)],
    ]);

    it('refuses a demo account even with a valid token', function () {
        $user = User::factory()->create();
        $token = requestResetToken($user);
        $user->forceFill(['is_demo' => true])->save();

        $this->postJson('/api/auth/reset-password', resetPayload($user->email, $token))
            ->assertStatus(422)
            ->assertJsonValidationErrors('token');
    });

    it('rejects a password that is too short or not confirmed with 422 and keeps the link', function (array $passwords) {
        $user = User::factory()->create();
        $token = requestResetToken($user);

        $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => $token, ...$passwords])
            ->assertStatus(422)
            ->assertJsonValidationErrors('password')
            ->assertJsonMissingValidationErrors('token');

        $this->postJson('/api/auth/reset-password', resetPayload($user->email, $token))->assertNoContent();
    })->with([
        '7 characters' => [['password' => 'seven77', 'password_confirmation' => 'seven77']],
        'not confirmed' => [['password' => 'long-enough', 'password_confirmation' => 'something-else']],
        'NUL character' => [['password' => "long-enough\0", 'password_confirmation' => "long-enough\0"]],
    ]);

    it('takes no row lock for a refused link, so refusals never wait for each other', function (string $email) {
        requestResetToken(User::factory()->create(['email' => 'known@example.com']));
        DB::enableQueryLog();

        $this->postJson('/api/auth/reset-password', resetPayload($email, 'wrong'))->assertStatus(422);

        expect(collect(DB::getQueryLog())->pluck('query')->implode(' '))->not->toContain('for update');
    })->with(['open link' => 'known@example.com', 'unknown address' => 'nobody@example.com']);

    it('refuses a link that another request uses up just before the lock', function () {
        $user = User::factory()->create();
        $token = requestResetToken($user);
        DB::connection()->beforeExecuting(function (string $query): void {
            if (str_contains($query, 'for update')) {
                DB::table('password_reset_tokens')->delete();
            }
        });

        $this->postJson('/api/auth/reset-password', resetPayload($user->email, $token))
            ->assertStatus(422)
            ->assertJsonValidationErrors('token');

        expect(Hash::check('password', $user->refresh()->password))->toBeTrue();
    });

    it('shares the login throttle of 10 a minute', function () {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->postJson('/api/auth/forgot-password')->assertStatus(422);
            $this->postJson('/api/auth/reset-password')->assertStatus(422);
        }

        $this->postJson('/api/auth/forgot-password')->assertStatus(429)->assertHeader('Retry-After');
        $this->postJson('/api/auth/reset-password')->assertStatus(429);
    });
});
