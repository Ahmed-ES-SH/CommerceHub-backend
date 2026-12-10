<?php

namespace App\Domain\Identity\Actions;

use App\Domain\Identity\Models\User;

/**
 * Creates a customer account (US-AUTH-01). Every account starts as a customer; it becomes a
 * vendor only by creating a store.
 */
class RegisterUser
{
    public function handle(string $name, string $email, string $password): User
    {
        return User::create([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ]);
    }
}
