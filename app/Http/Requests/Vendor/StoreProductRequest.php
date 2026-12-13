<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Support\CatalogLimits;
use App\Domain\Catalog\Support\OptionNames;
use App\Domain\Stores\Models\Store;
use App\Http\Requests\Vendor\Concerns\ValidatesCatalogInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreProductRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['sometimes', 'string', 'max:180', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('products', 'slug')->where('store_id', $store->id)],
            'description' => ['nullable', 'string', 'max:10000'],
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('is_active', true)],
            'status' => ['required', Rule::enum(ProductStatus::class)->only([ProductStatus::Draft, ProductStatus::Active])],
            'variants' => ['required', 'array', 'min:1', 'max:'.CatalogLimits::MAX_VARIANTS],
            'variants.*.sku' => ['required', 'string', 'max:'.CatalogLimits::MAX_SKU_LENGTH, Rule::unique('product_variants', 'sku')->where('store_id', $store->id)],
            'variants.*.attributes' => ['present', 'array'],
            'variants.*.attributes.*' => ['required'],
            'variants.*.price_cents' => ['required', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_PRICE_CENTS],
            'variants.*.compare_at_price_cents' => ['nullable', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_PRICE_CENTS],
            'variants.*.on_hand' => ['required', 'integer', 'min:0', 'max:'.CatalogLimits::MAX_STOCK],
            'variants.*.position' => ['sometimes', 'integer', 'min:0'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $validator->errors()->has('category_id')) {
                $this->validateActiveLevelTwoCategory($validator, $this->input('category_id'));
            }
            $this->validateVariants($validator);
        }];
    }

    private function validateVariants(Validator $validator): void
    {
        $seenSignatures = [];
        $seenSkus = [];
        $variants = $this->input('variants', []);
        if (! is_array($variants)) {
            return;
        }

        $attributeSets = [];

        foreach ($variants as $index => $variant) {
            if (! is_array($variant)) {
                continue;
            }
            $this->validateCompareAtPrice(
                $validator,
                $variant['price_cents'] ?? null,
                $variant['compare_at_price_cents'] ?? null,
                "variants.{$index}.compare_at_price_cents",
            );
            if (! is_array($variant['attributes'] ?? null)) {
                continue;
            }
            $attributeSets[] = $variant['attributes'];
            $this->validateUniqueRequestSku($validator, $variant, "variants.{$index}.sku", $seenSkus);
            $errorKey = "variants.{$index}.attributes";
            if (! $this->validateAttributeKeysAndValues($validator, $variant['attributes'], $errorKey)) {
                continue;
            }
            $this->validateUniqueRequestOptionSignature($validator, $variant['attributes'], $errorKey, $seenSignatures);
        }

        if (OptionNames::exceedLimit($attributeSets)) {
            $validator->errors()->add('variants', 'A product may have at most '.CatalogLimits::MAX_OPTION_NAMES.' option names.');
        }
    }

    /**
     * @param  array<string, mixed>  $variant
     * @param  array<string, true>  $seenSkus  SKUs of the earlier variants in the same request
     */
    private function validateUniqueRequestSku(Validator $validator, array $variant, string $errorKey, array &$seenSkus): void
    {
        if (! isset($variant['sku'])) {
            return;
        }

        $sku = (string) $variant['sku'];
        if (isset($seenSkus[$sku])) {
            $validator->errors()->add($errorKey, 'Each variant must have a unique SKU.');
        }

        $seenSkus[$sku] = true;
    }
}
