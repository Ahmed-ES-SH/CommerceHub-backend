<?php

namespace App\Http\Requests\Public;

use App\Domain\Catalog\Enums\SearchSort;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the search (contracts/public.md §Search). An empty parameter arrives as null, so an
 * empty `store` or `sort` counts as not sent.
 */
class SearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:2', 'max:100'],
            'store' => ['nullable', 'string', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'sort' => ['nullable', Rule::enum(SearchSort::class)],
            'page' => ['sometimes', 'integer', 'min:1'],
        ];
    }

    public function sort(): ?SearchSort
    {
        return $this->enum('sort', SearchSort::class);
    }
}
