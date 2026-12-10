<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use Laravel\Sanctum\NewAccessToken;

/**
 * Issues the personal access token the BFF keeps in its httpOnly cookie. Tokens expire after
 * one week; `sanctum:prune-expired` removes them later (research R3).
 */
class IssueApiToken
{
    public function handle(User $user): NewAccessToken
    {
        return $user->createToken('bff', ['*'], now()->plus(weeks: 1));
    }
}
