<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Support\CatalogLimits;
use App\Domain\Catalog\Support\OptionNames;
use App\Http\Requests\Vendor\Concerns\ValidatesCatalogInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * The shape of an option rename. Whether the names fit the product is checked by
 * RenameProductOptions, on the locked variants.
 */
class ProductOptionRenameRequest extends FormRequest
{
    use ValidatesCatalogInput;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'renames' => ['required', 'list', 'max:'.CatalogLimits::MAX_OPTION_NAMES],
            'renames.*.from' => ['required', 'string'],
            'renames.*.to' => ['required', 'string'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            $this->validateNewNames($validator);
            $this->validateListedOnce($validator, 'from');
            $this->validateListedOnce($validator, 'to');
        }];
    }

    private function validateNewNames(Validator $validator): void
    {
        foreach ($this->input('renames') as $index => $rename) {
            if (! $this->isValidAttributeText($rename['to'])) {
                $validator->errors()->add("renames.{$index}.to", 'An option name must be 1 to '.CatalogLimits::MAX_ATTRIBUTE_LENGTH.' characters without ":" or "|".');
            }
        }
    }

    private function validateListedOnce(Validator $validator, string $field): void
    {
        $seenNames = [];

        foreach ($this->input('renames') as $index => $rename) {
            $name = OptionNames::normalize($rename[$field]);
            if (isset($seenNames[$name])) {
                $validator->errors()->add("renames.{$index}.{$field}", 'Each option name may be listed once.');
            }
            $seenNames[$name] = true;
        }
    }
}
