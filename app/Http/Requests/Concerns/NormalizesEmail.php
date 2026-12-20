<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Support\Str;

/**
 * Emails are compared and stored trimmed and lower-cased (`data-model.md` `User.email`), so the
 * rules must see the normalized value.
 */
trait NormalizesEmail
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }
}
