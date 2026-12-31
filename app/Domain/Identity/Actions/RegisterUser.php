<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

/**
 * Creates a customer account (US-AUTH-01). Every account starts as a customer; it becomes a
 * vendor only by creating a store.
 */
class RegisterUser
{
    /**
     * @throws ValidationException when another request registered the email first
     */
    public function handle(string $name, #[\SensitiveParameter] string $email, #[\SensitiveParameter] string $password, string $locale): User
    {
        try {
            return User::create([
                'name' => $name,
                'email' => $email,
                'password' => $password,
                'locale' => $locale,
            ]);
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => __('validation.unique', ['attribute' => 'email'])]);
        }
    }
}
