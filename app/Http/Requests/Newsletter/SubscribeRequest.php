<?php

namespace App\Http\Requests\Newsletter;

use App\Http\Requests\Concerns\NormalizesEmail;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A sign-up for a store's newsletter (contracts/public.md §Newsletter). `website` is a hidden field
 * that only bots fill in; it has no rule, so no value of it is ever refused.
 */
class SubscribeRequest extends FormRequest
{
    use NormalizesEmail;

    /**
     * Whitespace, line breaks and control characters. `email:rfc` lets some of them through, and they
     * would break the lines of the export.
     */
    private const string BLANK_OR_CONTROL = '/[\s\p{Cc}]/u';

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'email' => ['bail', 'required', 'string', 'email:rfc', 'max:255', 'not_regex:'.self::BLANK_OR_CONTROL],
            'consent' => ['accepted'],
        ];
    }

    public function isFromBot(): bool
    {
        return $this->filled('website');
    }
}
