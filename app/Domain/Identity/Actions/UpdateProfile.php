<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use App\Domain\Identity\Support\EmailCodes;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Changes the user's name, email, password and language together or not at all (US-AUTH-05, FR-047).
 * The request has checked the current password already.
 */
class UpdateProfile
{
    public function __construct(
        private readonly EmailCodes $emailCodes,
        private readonly SendEmailCode $sendEmailCode,
    ) {}

    /**
     * @param  array{name?: string, email?: string, password?: string, locale?: string}  $changes  without an email equal to the current one
     * @param  string  $pageLocale  the language of the code sent to a new email
     *
     * @throws ValidationException when another request took the email or changed the password first
     */
    public function handle(User $user, #[\SensitiveParameter] array $changes, string $pageLocale): User
    {
        try {
            $updated = DB::transaction(fn (): User => $this->save($user, $changes));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }

        if (isset($changes['email'])) {
            // The address is saved. Confirming it is optional, so a failure here is only logged.
            rescue(function () use ($updated, $pageLocale): void {
                $this->emailCodes->forget($updated);
                $this->sendEmailCode->handle($updated, $pageLocale);
            });
        }

        return $updated;
    }

    /**
     * @param  array{name?: string, email?: string, password?: string, locale?: string}  $changes
     */
    private function save(User $user, #[\SensitiveParameter] array $changes): User
    {
        $locked = User::query()->lockForUpdate()->findOrFail($user->id);

        if (isset($changes['email']) || isset($changes['password'])) {
            // The password was checked before the lock: a reset in between must win.
            if ($locked->password !== $user->password) {
                throw ValidationException::withMessages(['current_password' => __('validation.current_password')]);
            }

            Password::deleteToken($locked);
        }

        $locked->fill($changes);

        if (isset($changes['email'])) {
            $locked->email_verified_at = null;
        }

        $locked->save();

        if (isset($changes['password'])) {
            $locked->tokens()->whereKeyNot($user->currentAccessToken()->getKey())->delete();
        }

        return $locked;
    }
}
