<?php

namespace App\Domain\Identity\Support;

use App\Domain\Identity\Enums\EmailCodeResult;
use App\Domain\Identity\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * The open confirmation code of each user, hashed in the cache (data-model.md §User, research R23).
 * A code belongs to the address it was sent to.
 */
class EmailCodes
{
    public function __construct(private readonly Repository $cache) {}

    /**
     * Replaces the user's open code and returns the new one.
     */
    public function issue(User $user, CarbonInterface $expiresAt): string
    {
        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);

        $this->cache->put($this->key($user), [
            'id' => (string) Str::uuid(), // Tries are counted per code, so a new one starts at zero.
            'email' => $user->email,
            'hash' => Hash::make($code),
        ], $expiresAt);

        return $code;
    }

    /**
     * Checks a typed code. The right one and the last wrong try both end the open code.
     */
    public function redeem(User $user, #[\SensitiveParameter] string $code): EmailCodeResult
    {
        $open = $this->cache->get($this->key($user));

        if ($open === null || $open['email'] !== $user->email) {
            return EmailCodeResult::Expired;
        }

        // Counted before the check, in one atomic step: parallel guesses get no extra tries.
        $maxTries = config('commerce.email_code.max_tries');
        $tries = RateLimiter::hit("email-code-tries:{$open['id']}", 60 * config('commerce.email_code.minutes'));
        $isRight = $tries <= $maxTries && Hash::check($code, $open['hash']);

        if ($isRight || $tries >= $maxTries) {
            $this->forget($user);
        }

        return match (true) {
            $isRight => EmailCodeResult::Accepted,
            $tries >= $maxTries => EmailCodeResult::Expired,
            default => EmailCodeResult::Wrong,
        };
    }

    public function forget(User $user): void
    {
        $this->cache->forget($this->key($user));
    }

    private function key(User $user): string
    {
        return "email-code:{$user->id}";
    }
}
