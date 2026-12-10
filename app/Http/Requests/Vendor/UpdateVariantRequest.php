<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Support\CatalogLimits;
use App\Domain\Stores\Models\Store;
use App\Http\Requests\Vendor\Concerns\ValidatesCatalogInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateVariantRequest extends FormRequest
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
        $variant = $this->catalogVariant();

        return [
            'sku' => ['sometimes', 'required', 'string', 'max:'.CatalogLimits::MAX_SKU_LENGTH, Rule::unique('product_variants', 'sku')->where('store_id', $store->id)->ignore($variant->id)],
            'attributes' => ['sometimes', 'array'],
            'attributes.*' => ['required'],
            'price_cents' => ['sometimes', 'required', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_PRICE_CENTS],
            'compare_at_price_cents' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_PRICE_CENTS],
            'position' => ['sometimes', 'integer', 'min:0'],
            'status' => ['sometimes', Rule::enum(VariantStatus::class)],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $attributes = $this->input('attributes');
            if (is_array($attributes) && $this->validateAttributeKeysAndValues($validator, $attributes, 'attributes')) {
                $this->validateProductOptionSignature(
                    $validator,
                    $this->catalogProduct(),
                    $attributes,
                    'attributes',
                    $this->catalogVariant(),
                );
            }
            $variant = $this->catalogVariant();
            $price = $this->input('price_cents', $variant->price_cents);
            $compareAt = $this->input('compare_at_price_cents', $variant->compare_at_price_cents);
            $this->validateCompareAtPrice($validator, $price, $compareAt, 'compare_at_price_cents');
        }];
    }
}
