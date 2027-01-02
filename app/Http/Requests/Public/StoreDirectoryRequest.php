<?php

namespace App\Http\Requests\Public;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The query of the store directory (contracts/public.md §The store directory). An empty `category`
 * arrives as null, so it counts as not sent. `page` has no rule: the paginator reads any value that
 * isn't a page number as 1.
 */
class StoreDirectoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return ['category' => ['nullable', 'string', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/']];
    }
}
