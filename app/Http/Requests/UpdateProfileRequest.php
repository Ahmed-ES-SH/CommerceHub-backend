<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalizesEmail;
use App\Support\ApiException;
use App\Support\EmailLocale;
use App\Support\ErrorCode;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Only sent fields change. An email equal to the current one is no change, so it needs no password
 * and demo users may send it.
 */
class UpdateProfileRequest extends FormRequest
{
    use NormalizesEmail;

    /**
     * @throws ApiException DEMO_RESTRICTED
     */
    public function authorize(): bool
    {
        if ($this->user()->is_demo && $this->changesCredentials()) {
            throw new ApiException(ErrorCode::DemoRestricted, 'Demo accounts cannot change their email or password.');
        }

        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique('users', 'email')->ignore($this->user())],
            'password' => ['sometimes', 'required', 'string', 'confirmed', 'different:current_password', Password::defaults()],
            // Bcrypt stops reading at a NUL character, so anything after one would be accepted.
            'current_password' => [Rule::excludeIf(! $this->changesCredentials()), 'required', 'string', 'not_regex:/\x00/', 'current_password:sanctum'],
            'locale' => ['sometimes', 'required', 'string', Rule::in(EmailLocale::SUPPORTED)],
        ];
    }

    /**
     * The validated fields that really change something.
     *
     * @return array{name?: string, email?: string, password?: string, locale?: string}
     */
    public function changes(): array
    {
        $changes = $this->safe()->only(['name', 'email', 'password', 'locale']);

        return $this->changesEmail() ? $changes : Arr::except($changes, 'email');
    }

    private function changesCredentials(): bool
    {
        return $this->has('password') || $this->changesEmail();
    }

    private function changesEmail(): bool
    {
        return $this->has('email') && $this->input('email') !== $this->user()->email;
    }
}
