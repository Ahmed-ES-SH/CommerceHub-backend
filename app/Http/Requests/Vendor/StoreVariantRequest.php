<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Support\CatalogLimits;
use App\Domain\Stores\Models\Store;
use App\Http\Requests\Vendor\Concerns\ValidatesCatalogInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreVariantRequest extends FormRequest
{
    use ValidatesCatalogInput;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        /** @var Store $store */
        $store = app(Store::class);

        return [
            'sku' => ['required', 'string', 'max:'.CatalogLimits::MAX_SKU_LENGTH, Rule::unique('product_variants', 'sku')->where('store_id', $store->id)],
            'attributes' => ['present', 'array'],
            'attributes.*' => ['required'],
            'price_cents' => ['required', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_PRICE_CENTS],
            'compare_at_price_cents' => ['nullable', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_PRICE_CENTS],
            'on_hand' => ['sometimes', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_STOCK],
            'position' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $attributes = $this->input('attributes');
            if (is_array($attributes) && $this->validateAttributeKeysAndValues($validator, $attributes, 'attributes')) {
                $this->validateProductOptionSignature($validator, $this->catalogProduct(), $attributes, 'attributes');
            }
            $this->validateCompareAtPrice(
                $validator,
                $this->input('price_cents'),
                $this->input('compare_at_price_cents'),
                'compare_at_price_cents',
            );
        }];
    }
}
