<?php

namespace App\Mail;

use App\Support\FrontendUrl;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\SentMessage;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;

/**
 * The 6-digit code that confirms an email address (US-AUTH-01 AC6). Encrypted in the queue, because
 * the code is stored only as a hash everywhere else.
 */
#[Tries(3)]
#[Backoff(5, 15)]
class EmailCodeMail extends Mailable implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $code, public readonly CarbonInterface $expiresAt) {}

    /**
     * Skips a code that expired while it waited in the queue: the email would promise one that no
     * longer works.
     */
    public function send($mailer): ?SentMessage
    {
        return $this->expiresAt->lessThanOrEqualTo(now()) ? null : parent::send($mailer);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('mail.email_code.subject'));
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.email-code',
            text: 'mail.email-code-text',
            with: [
                'minutes' => config('commerce.email_code.minutes'),
                'verifyUrl' => FrontendUrl::to('/'.app()->getLocale().'/verify-email'),
            ],
        );
    }
}
