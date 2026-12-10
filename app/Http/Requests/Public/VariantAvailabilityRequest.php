<?php

namespace App\Http\Requests\Public;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class VariantAvailabilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'ids' => [
                'required',
                'string',
                'regex:/^[1-9]\d{0,17}(,[1-9]\d{0,17})*$/',
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! is_string($value) || preg_match('/^[1-9]\d{0,17}(,[1-9]\d{0,17})*$/', $value) !== 1) {
                        return;
                    }

                    $distinctIds = array_unique(explode(',', $value));

                    if (count($distinctIds) > 50) {
                        $fail('The :attribute must contain between 1 and 50 distinct ids.');
                    }
                },
            ],
        ];
    }

    /** @return array<int, int> */
    public function variantIds(): array
    {
        return array_values(array_unique(array_map('intval', explode(',', $this->validated('ids')))));
    }
}
