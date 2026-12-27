<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Coupons\Enums\CouponType;
use App\Domain\Coupons\Support\CouponCode;
use App\Http\Requests\Vendor\Concerns\ValidatesCouponInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A new coupon (contracts/vendor.md §Adding a coupon).
 */
class StoreCouponRequest extends FormRequest
{
    use ValidatesCouponInput;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['code' => CouponCode::read($this->input('code'))]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'code' => ['bail', 'required', 'string', function (string $attribute, string $value, Closure $fail): void {
                if (! CouponCode::isWellFormed($value)) {
                    $fail('The code must be 3 to 40 letters A to Z, digits, hyphens or underscores.');
                }
            }],
            'type' => ['required', Rule::enum(CouponType::class)],
            ...$this->valueRules(),
            ...$this->termRules(),
            'is_active' => ['required', 'boolean'],
        ];
    }
}
