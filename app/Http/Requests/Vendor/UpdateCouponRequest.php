<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Stores\Models\Store;
use App\Http\Requests\Vendor\Concerns\ValidatesCouponInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A change of the sent fields of a coupon (contracts/vendor.md §Changing a coupon). `code` and `type`
 * have no rule, so they are ignored: the value rules get the saved type.
 */
class UpdateCouponRequest extends FormRequest
{
    use ValidatesCouponInput;

    private ?Coupon $resolvedCoupon = null;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['type' => $this->coupon()->type->value]);
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            ...array_map(fn (array $rules): array => ['sometimes', ...$rules], $this->valueRules()),
            ...$this->termRules(),
            'is_active' => ['sometimes', 'required', 'boolean'],
        ];
    }

    /**
     * The coupon named by the route, looked up through the vendor's own store.
     */
    public function coupon(): Coupon
    {
        return $this->resolvedCoupon ??= app(Store::class)->coupons()->findOrFail((int) $this->route('coupon'));
    }
}
