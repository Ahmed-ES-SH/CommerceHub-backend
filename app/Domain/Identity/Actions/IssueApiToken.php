<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\NewAccessToken;

/**
 * Issues the personal access token the BFF keeps in its httpOnly cookie. Tokens expire after
 * one week; `sanctum:prune-expired` removes them later (research R3).
 *
 * A reset or a password change deletes the tokens that exist while it holds the row lock. Taking the
 * same lock here keeps a login that checked the old password from adding one afterwards.
 */
class IssueApiToken
{
    /**
     * @throws ValidationException when the password is no longer the one on the given user
     */
    public function handle(User $user): NewAccessToken
    {
        return DB::transaction(function () use ($user): NewAccessToken {
            $storedPassword = User::query()->whereKey($user->id)->lockForUpdate()->value('password');

            if ($storedPassword !== $user->password) {
                throw ValidationException::withMessages(['email' => __('auth.failed')]);
            }

            return $user->createToken('bff', ['*'], now()->plus(weeks: 1));
        });
    }
}
