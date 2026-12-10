<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Logs out one session: deletes the token the request was made with, leaving the user's other
 * sessions signed in (US-AUTH-01 AC2).
 */
class RevokeCurrentToken
{
    public function handle(User $user): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
    }
}
