<?php

use App\Domain\Identity\Actions\SendEmailCode;
use App\Domain\Identity\Models\User;
use App\Mail\EmailCodeMail;
use App\Mail\ResetPasswordMail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;

/*
 * Confirming an email address with a 6-digit code (US-AUTH-01 AC6, FR-004, research R23). It is
 * optional: nothing in the product waits for it.
 */

beforeEach(function () {
    config(['app.frontend_url' => 'https://shop.test']);
});

function register(string $email = 'ada@example.com'): TestResponse
{
    return test()->postJson('/api/auth/register', [
        'name' => 'Ada',
        'email' => $email,
        'password' => 'correct-horse-battery',
        'password_confirmation' => 'correct-horse-battery',
    ]);
}

/**
 * Asks for a code and returns the one that was emailed. Needs Mail::fake().
 */
function requestCode(User $user): string
{
    onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(202)->assertExactJson(['data' => ['status' => 'accepted']]);

    return Mail::queued(EmailCodeMail::class)->last()->code;
}

/**
 * Six digits that are not the code.
 */
function wrongCode(string $code): string
{
    return $code === '000000' ? '111111' : '000000';
}

/**
 * The code is hidden from stack traces, so the log test sees only what the app itself writes.
 */
function confirmCode(User $user, #[SensitiveParameter] mixed $code): TestResponse
{
    return onNewDevice($user)->postJson('/api/auth/email/confirm', ['code' => $code]);
}

describe('US-AUTH-01 AC6 sending the code', function () {
    it('emails a 6-digit code after registration, in the language of the page', function (string $language, string $subject, string $direction) {
        $this->withHeader('Accept-Language', $language);
        register()->assertCreated()->assertJsonPath('data.user.email_verified_at', null);

        $sent = Mail::mailer()->getSymfonyTransport()->messages()->sole();
        $message = $sent->getOriginalMessage();
        preg_match('/^\d{6}$/m', $message->getTextBody(), $code);

        expect($sent->getEnvelope()->getRecipients()[0]->getAddress())->toBe('ada@example.com')
            ->and($message->getSubject())->toBe($subject)
            ->and($message->getTextBody())->toContain("https://shop.test/{$language}/verify-email")
            ->and($message->getHtmlBody())->toContain($code[0], "dir=\"{$direction}\"");
        confirmCode(User::query()->sole(), $code[0])->assertOk();
    })->with([
        'English' => ['en', 'Your CommerceHub verification code', 'ltr'],
        'Arabic' => ['ar', 'رمز التحقّق من CommerceHub', 'rtl'],
    ]);

    it('still registers with 201 when the code cannot be queued, and logs why', function () {
        Exceptions::fake();
        config(['queue.default' => 'redis', 'database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => 1]);

        register()->assertCreated();

        expect(User::query()->count())->toBe(1);
        Exceptions::assertReported(RedisException::class);
    });

    it('sends nothing to a confirmed address or a demo user, and answers 202', function (array $attributes) {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $user->forceFill($attributes)->save();

        onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(202);

        Mail::assertNothingQueued();
    })->with([
        'confirmed' => [['email_verified_at' => '2026-12-01 12:00:00']],
        'demo' => [['is_demo' => true]],
    ]);

    it('sends again only after 30 seconds', function () {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        requestCode($user);

        onNewDevice($user)->postJson('/api/auth/email/code')
            ->assertStatus(429)
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
            ->assertHeader('Retry-After', 30);

        $this->travel(31)->seconds();
        onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(202);
    });

    it('sends at most 5 codes an hour, counting registration and email changes', function () {
        Mail::fake();
        register()->assertCreated();
        $user = User::query()->sole();
        onNewDevice($user)->patchJson('/api/me', ['email' => 'second@example.com', 'current_password' => 'correct-horse-battery'])->assertOk();

        for ($resend = 1; $resend <= 3; $resend++) {
            $lastCode = requestCode($user);
            $this->travel(31)->seconds();
        }
        Mail::assertQueuedCount(5);

        $response = onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(3000)->toBeLessThanOrEqual(3600);
        Mail::assertQueuedCount(5);
        confirmCode($user, $lastCode)->assertOk();
    });

    it('saves an email change over the hourly limit, drops the old code and sends nothing', function () {
        Mail::fake();
        $user = User::factory()->unverified()->create(['email' => 'old@example.com']);
        for ($resend = 1; $resend <= 5; $resend++) {
            $code = requestCode($user);
            $this->travel(31)->seconds();
        }

        onNewDevice($user)->patchJson('/api/me', ['email' => 'new@example.com', 'current_password' => 'password'])
            ->assertOk()
            ->assertJsonPath('data.email', 'new@example.com');

        Mail::assertQueuedCount(5);
        confirmCode($user, $code)->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');
        onNewDevice($user)->patchJson('/api/me', ['email' => 'old@example.com', 'current_password' => 'password'])->assertOk();
        confirmCode($user, $code)->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');

        $this->travel(1)->hours();
        onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(202);
        Mail::assertQueuedCount(6);
    });

    it('sends at most 10 codes an hour to one address, whichever accounts ask', function () {
        Mail::fake();
        $moveTo = fn (User $user, string $email): TestResponse => onNewDevice($user)
            ->patchJson('/api/me', ['email' => $email, 'current_password' => 'password'])
            ->assertOk();
        $codesTo = fn (string $email): int => Mail::queued(EmailCodeMail::class, fn (EmailCodeMail $mail) => $mail->hasTo($email))->count();
        foreach (range(1, 10) as $account) {
            $user = User::factory()->create();
            $moveTo($user, 'Victim@Example.com');
            $moveTo($user, "account-{$account}@example.com");
        }
        $late = User::factory()->create();

        $moveTo($late, 'victim@example.com');
        $response = onNewDevice($late)->postJson('/api/auth/email/code')->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
        expect((int) $response->headers->get('Retry-After'))->toBeGreaterThan(3000)->toBeLessThanOrEqual(3600);

        $moveTo($late, 'late@example.com');
        register('victim@example.com')->assertCreated();
        expect($codesTo('victim@example.com'))->toBe(10)
            ->and($codesTo('late@example.com'))->toBe(1);

        $this->travel(1)->hours();
        onNewDevice(User::query()->where('email', 'victim@example.com')->sole())->postJson('/api/auth/email/code')->assertStatus(202);
        expect($codesTo('victim@example.com'))->toBe(11);
    });

    it('does not count a refused send against the hourly limit of the account', function () {
        Mail::fake();
        config(['commerce.rate_limits.email-code.per_hour_per_address' => 0]);
        $user = User::factory()->unverified()->create();
        for ($refusal = 1; $refusal <= 5; $refusal++) {
            onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(429);
            $this->travel(31)->seconds();
        }
        config(['commerce.rate_limits.email-code.per_hour_per_address' => 10]);

        onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(202);

        Mail::assertQueuedCount(1);
    });

    it('has no wait left when the limits reset between the refusal and the answer', function () {
        $user = User::factory()->unverified()->create();

        expect(app(SendEmailCode::class)->secondsUntilNextSend($user))->toBe(0);
    });

    it('sends a queued code only while it still works', function (int $seconds, int $emails) {
        $this->freezeSecond();
        config(['queue.default' => 'database']);
        onNewDevice(User::factory()->unverified()->create())->postJson('/api/auth/email/code')->assertStatus(202);

        $this->travel($seconds)->seconds();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true]);

        expect(Mail::mailer()->getSymfonyTransport()->messages())->toHaveCount($emails)
            ->and(DB::table('jobs')->count())->toBe(0)
            ->and(DB::table('failed_jobs')->count())->toBe(0);
    })->with(['after 14:59' => [899, 1], 'after 15:00' => [900, 0]]);

    it('keeps the code unreadable in the queue and in the cache', function () {
        config(['queue.default' => 'database', 'cache.default' => 'database']);
        Cache::clearResolvedInstances();
        $user = User::factory()->unverified()->create();

        onNewDevice($user)->postJson('/api/auth/email/code')->assertStatus(202);

        $command = json_decode(DB::table('jobs')->sole()->payload)->data->command;
        preg_match('/"code";s:6:"(\d{6})"/', Crypt::decrypt($command, false), $code);
        expect($command)->not->toContain('EmailCodeMail')
            ->and($code)->toHaveCount(2)
            ->and(DB::table('cache')->where('key', 'like', '%email-code%')->pluck('value')->implode(' '))
            ->toContain('$2y$')
            ->not->toContain($code[1]);
    });
});

describe('US-AUTH-01 AC6 confirming the code', function () {
    it('confirms the address, and answers 200 again when it is already confirmed', function () {
        $this->travelTo('2026-12-09 12:00:00');
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $code = requestCode($user);

        confirmCode($user, $code)
            ->assertOk()
            ->assertJsonPath('data.id', $user->id)
            ->assertJsonPath('data.email_verified_at', '2026-12-09T12:00:00+00:00');

        confirmCode($user, $code)->assertOk();
    });

    it('works for 15 minutes', function (int $seconds, int $status) {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $code = requestCode($user);

        $this->travel($seconds)->seconds();

        confirmCode($user, $code)->assertStatus($status);
    })->with(['after 14:59' => [899, 200], 'after 15:00' => [900, 422]]);

    it('answers CODE_INVALID four times, then ends the code with CODE_EXPIRED', function () {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $code = requestCode($user);

        for ($attempt = 1; $attempt <= 4; $attempt++) {
            confirmCode($user, wrongCode($code))->assertStatus(422)->assertJsonPath('code', 'CODE_INVALID')->assertJsonPath('errors', null);
        }
        confirmCode($user, wrongCode($code))->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');

        confirmCode($user, $code)->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');
        expect($user->refresh()->email_verified_at)->toBeNull();
    });

    it('still accepts the right code on the fifth try', function () {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $code = requestCode($user);
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            confirmCode($user, wrongCode($code));
        }

        confirmCode($user, $code)->assertOk();
    });

    it('replaces the old code, with five new tries', function () {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $oldCode = requestCode($user);
        for ($attempt = 1; $attempt <= 4; $attempt++) {
            confirmCode($user, wrongCode($oldCode));
        }
        $this->travel(31)->seconds();
        $newCode = requestCode($user);

        confirmCode($user, wrongCode($newCode))->assertJsonPath('code', 'CODE_INVALID');
        if ($oldCode !== $newCode) {
            confirmCode($user, $oldCode)->assertJsonPath('code', 'CODE_INVALID');
        }
        confirmCode($user, $newCode)->assertOk();
    });

    it('confirms only the address the code was sent to', function () {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $code = requestCode($user);
        $user->update(['email' => 'moved@example.com']);

        confirmCode($user, $code)->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');
    });

    it("does not accept another user's code", function () {
        Mail::fake();
        $code = requestCode(User::factory()->unverified()->create());

        confirmCode(User::factory()->unverified()->create(), $code)->assertStatus(422)->assertJsonPath('code', 'CODE_EXPIRED');
    });

    it('rejects anything but six digits with 422 and does not count it as a try', function (mixed $code) {
        Mail::fake();
        $user = User::factory()->unverified()->create();
        $rightCode = requestCode($user);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            confirmCode($user, $code)->assertStatus(422)->assertJsonPath('code', 'VALIDATION_FAILED')->assertJsonValidationErrors('code');
        }

        confirmCode($user, $rightCode)->assertOk();
    })->with(['five digits' => '12345', 'letters' => '12a456', 'a number' => 123456, 'missing' => null]);

    it('requires a signed-in user', function (string $uri) {
        $this->postJson($uri)->assertStatus(401)->assertJsonPath('code', 'UNAUTHENTICATED');
    })->with(['/api/auth/email/code', '/api/auth/email/confirm']);
});

it('lets someone open a store without confirming the address (FR-004)', function () {
    register()->assertCreated();

    onNewDevice(User::query()->sole())->postJson('/api/stores', ['name' => 'Nile Shirts', 'slug' => 'nile-shirts', 'description' => 'Printed in Cairo.'])->assertCreated();
});

it('writes no code, reset token or password to the log, not even in a stack trace', function () {
    Mail::fake();
    $user = User::factory()->unverified()->create();
    $code = requestCode($user);
    $this->postJson('/api/auth/forgot-password', ['email' => $user->email])->assertStatus(202);
    $resetToken = Mail::queued(ResetPasswordMail::class)->sole()->token;
    $newPassword = ['password' => 'typed-new-password', 'password_confirmation' => 'typed-new-password'];

    // Every write to the table fails from here on, deep inside each action.
    DB::statement('ALTER TABLE users ADD CONSTRAINT read_only CHECK (false) NOT VALID');
    $logs = captureLogs();

    confirmCode($user, $code)->assertStatus(500);
    $this->postJson('/api/auth/reset-password', ['email' => $user->email, 'token' => $resetToken, ...$newPassword])->assertStatus(500);
    onNewDevice($user)->patchJson('/api/me', [...$newPassword, 'current_password' => 'password'])->assertStatus(500);
    register('second@example.com')->assertStatus(500);

    expect($logs)->toHaveCount(4);
    $log = implode("\n", $logs->getArrayCopy());
    // PHP cuts the arguments in a stack trace to 15 characters.
    foreach (["'{$code}'", substr($resetToken, 0, 15), 'typed-new-passw', 'correct-horse-b'] as $secret) {
        expect($log)->not->toContain($secret);
    }
});

it('writes no address or password hash to the log when a query fails', function () {
    $logs = captureLogs();
    DB::statement('ALTER TABLE users RENAME COLUMN name TO renamed');

    register()->assertStatus(500);

    expect($logs)->toHaveCount(1)
        ->and($logs[0])->toContain('insert into "users"')
        ->not->toContain('ada@example.co')
        ->not->toContain('$2y$');
});

it('writes no code to the log when the queue is down', function () {
    config(['queue.default' => 'redis', 'database.redis.default.host' => '127.0.0.1', 'database.redis.default.port' => 1]);
    $logs = captureLogs();

    register()->assertCreated();

    expect($logs)->toHaveCount(1)
        ->and($logs[0])->toContain('EmailCodeMail')
        ->not->toMatch("/'\d{6}'/");
});
