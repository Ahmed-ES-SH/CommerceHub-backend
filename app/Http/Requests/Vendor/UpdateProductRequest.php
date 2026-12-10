<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Stores\Models\Store;
use App\Http\Requests\Vendor\Concerns\ValidatesCatalogInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProductRequest extends FormRequest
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
        $product = $this->catalogProduct();

        return [
            'name' => ['sometimes', 'required', 'string', 'max:160'],
            'slug' => ['sometimes', 'required', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('products', 'slug')->where('store_id', $store->id)->ignore($product->id)],
            'description' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'category_id' => ['sometimes', 'required', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'status' => ['sometimes', Rule::enum(ProductStatus::class)],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->exists('category_id') || $validator->errors()->has('category_id')) {
                return;
            }
            $this->validateActiveLevelTwoCategory($validator, $this->input('category_id'));
        }];
    }
}
