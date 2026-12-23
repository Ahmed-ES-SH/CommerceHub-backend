<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Stores\Support\StoreLimits;
use App\Http\Requests\Concerns\ValidatesStoreInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateStoreRequest extends FormRequest
{
    use ValidatesStoreInput;

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'required', 'string', 'max:'.StoreLimits::MAX_NAME_LENGTH],
            'description' => ['sometimes', 'required', 'string', 'max:'.StoreLimits::MAX_DESCRIPTION_LENGTH],
            ...$this->themeRules(),
        ];
    }
}
