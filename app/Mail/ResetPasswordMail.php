<?php

namespace App\Mail;

use App\Support\FrontendUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;

/**
 * The link to the frontend's "Set a new password" page (US-AUTH-04). Encrypted in the queue, because
 * the token opens the account.
 */
#[Tries(3)]
#[Backoff(5, 15)]
class ResetPasswordMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $email,
        public readonly string $token,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.reset_password.subject'));
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.reset-password',
            text: 'mail.reset-password-text',
            with: [
                'minutes' => config('auth.passwords.users.expire'),
                'resetUrl' => FrontendUrl::to('/'.app()->getLocale().'/reset-password', [
                    'email' => $this->email,
                    'token' => $this->token,
                ]),
            ],
        );
    }
}
