<?php

namespace App\Http\Requests\Vendor\Concerns;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\CatalogLimits;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Stores\Models\Store;
use Illuminate\Validation\Validator;

/**
 * Catalog rules shared by the vendor product and variant requests; limits come from CatalogLimits.
 */
trait ValidatesCatalogInput
{
    private ?Product $resolvedCatalogProduct = null;

    private ?ProductVariant $resolvedCatalogVariant = null;

    /**
     * Attribute values must be scalar, and keys and values may not contain the signature
     * delimiters `:` and `|`, or two different option sets could share a signature. Keys must stay
     * unique after the signature's trim and lower-casing.
     *
     * @param  array<string|int, mixed>  $attributes
     */
    protected function validateAttributeKeysAndValues(Validator $validator, array $attributes, string $errorKey): bool
    {
        if (count($attributes) > CatalogLimits::MAX_OPTION_NAMES) {
            $validator->errors()->add($errorKey, 'A variant may have at most '.CatalogLimits::MAX_OPTION_NAMES.' attributes.');

            return false;
        }

        $normalizedKeys = [];

        foreach ($attributes as $key => $value) {
            if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
                $validator->errors()->add($errorKey, 'Attribute values must be strings or numbers.');

                return false;
            }

            if (! $this->isValidAttributeText((string) $key) || ! $this->isValidAttributeText((string) $value)) {
                $validator->errors()->add($errorKey, 'Attribute keys and values must be 1 to '.CatalogLimits::MAX_ATTRIBUTE_LENGTH.' characters without ":" or "|".');

                return false;
            }

            $normalizedKey = mb_strtolower(trim((string) $key));
            if (isset($normalizedKeys[$normalizedKey])) {
                $validator->errors()->add($errorKey, 'Attribute keys must be unique ignoring case and surrounding spaces.');

                return false;
            }

            $normalizedKeys[$normalizedKey] = true;
        }

        /** @var array<string, string|int|float> $attributes */
        if (mb_strlen(OptionsSignature::from($attributes)) > CatalogLimits::MAX_SIGNATURE_LENGTH) {
            $validator->errors()->add($errorKey, 'The attributes are too long in total.');

            return false;
        }

        return true;
    }

    /**
     * @param  array<string, string|int|float>  $attributes
     * @param  array<string, true>  $seenSignatures  signatures of the earlier variants in the same request
     */
    protected function validateUniqueRequestOptionSignature(Validator $validator, array $attributes, string $errorKey, array &$seenSignatures): void
    {
        $signature = OptionsSignature::from($attributes);

        if (isset($seenSignatures[$signature])) {
            $validator->errors()->add($errorKey, 'Each variant must have a unique option combination.');
        }

        $seenSignatures[$signature] = true;
    }

    /** @param array<string, string|int|float> $attributes */
    protected function validateProductOptionSignature(Validator $validator, Product $product, array $attributes, string $errorKey, ?ProductVariant $exceptVariant = null): void
    {
        $variants = $product->variants()->where('options_signature', OptionsSignature::from($attributes));

        if ($exceptVariant !== null) {
            $variants->whereKeyNot($exceptVariant->id);
        }

        if ($variants->exists()) {
            $validator->errors()->add($errorKey, 'Each variant must have a unique option combination.');
        }
    }

    protected function validateActiveLevelTwoCategory(Validator $validator, mixed $categoryId): void
    {
        if (! is_numeric($categoryId) || (int) $categoryId < 1) {
            return;
        }

        $category = Category::query()->find((int) $categoryId);
        if ($category === null || $category->parent_id === null || ! $category->is_active) {
            $validator->errors()->add('category_id', 'Choose an active level-two category.');
        }
    }

    protected function validateCompareAtPrice(Validator $validator, mixed $price, mixed $compareAtPrice, string $errorKey): void
    {
        if (is_numeric($price) && is_numeric($compareAtPrice) && (int) $compareAtPrice <= (int) $price) {
            $validator->errors()->add($errorKey, 'Compare-at price must be greater than price.');
        }
    }

    /**
     * The product named by the route, looked up through the vendor's own store (research R15).
     */
    protected function catalogProduct(): Product
    {
        return $this->resolvedCatalogProduct ??= app(Store::class)
            ->products()
            ->findOrFail((int) $this->route('product'));
    }

    protected function catalogVariant(): ProductVariant
    {
        return $this->resolvedCatalogVariant ??= $this->catalogProduct()
            ->variants()
            ->findOrFail((int) $this->route('variantId'));
    }

    private function isValidAttributeText(string $text): bool
    {
        $trimmed = trim($text);

        return $trimmed !== ''
            && mb_strlen($trimmed) <= CatalogLimits::MAX_ATTRIBUTE_LENGTH
            && ! str_contains($trimmed, ':')
            && ! str_contains($trimmed, '|');
    }
}
