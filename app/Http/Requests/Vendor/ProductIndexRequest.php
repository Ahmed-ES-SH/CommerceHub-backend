<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Catalog\Data\VendorProductFilters;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VendorProductSort;
use App\Domain\Catalog\Enums\VendorStockFilter;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the seller's product list (contracts/vendor.md §Product list). An empty parameter
 * arrives as null, so it counts as not sent.
 */
class ProductIndexRequest extends FormRequest
{
    private const int DEFAULT_PER_PAGE = 20;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(ProductStatus::class)],
            'stock' => ['nullable', Rule::enum(VendorStockFilter::class)],
            'q' => ['nullable', 'string', 'max:255'],
            'sort' => ['nullable', Rule::enum(VendorProductSort::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function filters(): VendorProductFilters
    {
        return new VendorProductFilters(
            search: $this->validated('q'),
            status: $this->enum('status', ProductStatus::class),
            stock: $this->enum('stock', VendorStockFilter::class),
            sort: $this->enum('sort', VendorProductSort::class),
        );
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
