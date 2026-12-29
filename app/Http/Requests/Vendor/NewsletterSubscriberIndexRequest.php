<?php

namespace App\Http\Requests\Vendor;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The query of the seller's subscriber list (contracts/vendor.md §Subscriber list). An empty
 * parameter arrives as null, so it counts as not sent.
 */
class NewsletterSubscriberIndexRequest extends FormRequest
{
    private const int DEFAULT_PER_PAGE = 10;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            // PostgreSQL takes neither a NUL character nor bytes that aren't text.
            'q' => ['nullable', 'string', 'max:100', 'regex:/^[^\x00]*\z/u'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function search(): ?string
    {
        return $this->validated('q');
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
