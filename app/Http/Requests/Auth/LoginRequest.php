<?php

namespace App\Http\Requests\Auth;

use App\Domain\Identity\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email'],
            // Bcrypt stops reading at a NUL character, so anything after one would be accepted.
            'password' => ['required', 'string', 'not_regex:/\x00/'],
        ];
    }

    /**
     * Returns the user the credentials belong to. A wrong password and an unknown email get the
     * same message, so the response never reveals which emails are registered. A demo login that is
     * switched off gets it too, after the same password check.
     *
     * @throws ValidationException
     */
    public function authenticatedUser(): User
    {
        $user = User::query()->where('email', $this->string('email')->trim()->lower()->value())->first();

        if ($user === null || ! Hash::check($this->string('password')->value(), $user->password) || $user->isSwitchedOffDemoLogin()) {
            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        return $user;
    }
}
