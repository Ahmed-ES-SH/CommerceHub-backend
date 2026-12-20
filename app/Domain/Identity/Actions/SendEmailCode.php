<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\EmailCodes;
use App\Mail\EmailCodeMail;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Emails the user a new confirmation code (US-AUTH-01 AC6). Registration, email changes and resends
 * share two hourly limits: one per account, and one per address, because several accounts could flood
 * the same one.
 */
class SendEmailCode
{
    private const int SecondsPerHour = 3600;

    public function __construct(private readonly EmailCodes $emailCodes) {}

    /**
     * Returns false, leaving the open code as it is, when an hourly limit is used up.
     */
    public function handle(User $user, string $locale): bool
    {
        if (! $this->countSend($user)) {
            return false;
        }

        $expiresAt = now()->plus(minutes: config('commerce.email_code.minutes'));
        $code = $this->emailCodes->issue($user, $expiresAt);
        Mail::to($user->email)->locale($locale)->queue(new EmailCodeMail($code, $expiresAt));

        return true;
    }

    public function secondsUntilNextSend(User $user): int
    {
        $usedUp = array_filter(
            $this->hourlyLimits($user),
            fn (int $limit, string $key): bool => RateLimiter::tooManyAttempts($key, $limit),
            ARRAY_FILTER_USE_BOTH,
        );

        return max([0, ...array_map(RateLimiter::availableIn(...), array_keys($usedUp))]);
    }

    /**
     * Counts one email against every limit, or against none when one of them refuses it. Each count
     * is one atomic step, so parallel requests cannot pass a limit.
     */
    private function countSend(User $user): bool
    {
        $counted = [];

        foreach ($this->hourlyLimits($user) as $key => $limit) {
            $counted[] = $key;

            if (RateLimiter::hit($key, self::SecondsPerHour) > $limit) {
                array_walk($counted, fn (string $countedKey) => RateLimiter::decrement($countedKey, self::SecondsPerHour));

                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, int> emails allowed an hour, by counter key
     */
    private function hourlyLimits(User $user): array
    {
        $limits = config('commerce.rate_limits.email-code');

        return [
            "email-codes-sent:{$user->id}" => $limits['per_hour'],
            'email-codes-sent-to:'.hash('sha256', $user->email) => $limits['per_hour_per_address'],
        ];
    }
}
