<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Sets a new password from an emailed link and signs out every device (US-AUTH-04 AC2, AC3).
 */
class ResetPassword
{
    /**
     * Refusals take no lock: waiting for one another would make them slower for registered
     * addresses, and so show which addresses those are.
     *
     * @throws ValidationException when the link is expired, used or wrong, or the address has no real account
     */
    public function handle(
        #[\SensitiveParameter] string $email,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password,
    ): void {
        $status = Password::reset(
            ['email' => $email, 'is_demo' => false, 'token' => $token, 'password' => $password],
            fn (User $user, #[\SensitiveParameter] string $password) => $this->useLink($user, $token, $password),
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw $this->deadLink();
        }
    }

    /**
     * Checks the link again under the row lock, because a parallel request may have used it since.
     */
    private function useLink(User $user, #[\SensitiveParameter] string $token, #[\SensitiveParameter] string $password): void
    {
        DB::transaction(function () use ($user, $token, $password): void {
            $locked = User::query()->lockForUpdate()->findOrFail($user->id);

            if (! Password::tokenExists($locked, $token)) {
                throw $this->deadLink();
            }

            Password::deleteToken($locked);
            $locked->update(['password' => $password]);
            $locked->tokens()->delete();
        });
    }

    private function deadLink(): ValidationException
    {
        return ValidationException::withMessages(['token' => 'This password reset link is invalid or has expired.']);
    }
}
