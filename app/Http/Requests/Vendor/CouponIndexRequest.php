<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Coupons\Data\CouponFilters;
use App\Domain\Coupons\Enums\CouponSort;
use App\Domain\Coupons\Enums\CouponStatus;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The query of the seller's coupon list (contracts/vendor.md §Coupon list). An empty parameter
 * arrives as null, so it counts as not sent.
 */
class CouponIndexRequest extends FormRequest
{
    private const int DEFAULT_PER_PAGE = 10;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'status' => ['nullable', Rule::enum(CouponStatus::class)],
            'q' => ['nullable', 'string', 'max:100'],
            'sort' => ['nullable', Rule::enum(CouponSort::class)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }

    public function filters(): CouponFilters
    {
        return new CouponFilters(
            search: $this->validated('q'),
            status: $this->enum('status', CouponStatus::class),
            sort: $this->enum('sort', CouponSort::class),
        );
    }

    public function perPage(): int
    {
        return (int) ($this->validated('per_page') ?? self::DEFAULT_PER_PAGE);
    }
}
