<?php

namespace App\Http\Requests\Cart;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The guest cart to merge. `merge_id` lets the browser retry without adding the quantities twice.
 */
class MergeCartRequest extends CartLinesRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'merge_id' => ['nullable', 'uuid'],
        ];
    }

    public function mergeId(): ?string
    {
        return $this->validated('merge_id');
    }
}
