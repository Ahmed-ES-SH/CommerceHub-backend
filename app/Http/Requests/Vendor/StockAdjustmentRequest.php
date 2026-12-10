<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Support\CatalogLimits;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StockAdjustmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'delta' => ['required', 'integer', 'between:-'.CatalogLimits::MAX_STOCK.','.CatalogLimits::MAX_STOCK],
            'note' => ['required', 'string', 'max:255'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('delta') && $this->integer('delta') === 0) {
                $validator->errors()->add('delta', 'A stock adjustment must change on_hand.');
            }
        }];
    }
}
