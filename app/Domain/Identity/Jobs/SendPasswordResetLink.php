<?php

namespace App\Domain\Identity\Jobs;

use App\Domain\Identity\Models\User;
use App\Mail\ResetPasswordMail;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;

/**
 * Looks the address up and emails a reset link when it belongs to a real account (US-AUTH-04).
 * Doing this in the queue keeps the request equally fast for every address. Demo accounts get no
 * link, and the broker sends at most one a minute to an address: a retry must wait longer than that
 * (`auth.passwords.users.throttle`), or it would end without sending anything.
 */
#[Tries(3)]
#[Backoff(70)]
class SendPasswordResetLink implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $email, public readonly string $locale) {}

    public function handle(): void
    {
        try {
            Password::sendResetLink(
                ['email' => $this->email, 'is_demo' => false],
                function (User $user, #[\SensitiveParameter] string $token): void {
                    Mail::to($user->email)->locale($this->locale)->queue(new ResetPasswordMail($user->email, $token));
                },
            );
        } catch (UniqueConstraintViolationException) {
            // Another job for this address saved its token first and is sending that link. A retry
            // would replace the token and so kill the link.
        }
    }
}
