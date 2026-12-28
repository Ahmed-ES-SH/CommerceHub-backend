<?php

namespace App\Http\Requests\Vendor;

use App\Domain\Coupons\Data\Discount;
use App\Domain\Coupons\Enums\CouponType;
use App\Http\Requests\Vendor\Concerns\ValidatesCouponInput;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The rules to show on an example cart (contracts/vendor.md §The example cart). They are the ones in
 * the query, saved or not. An empty parameter arrives as null, so it counts as not sent.
 */
class CouponExampleRequest extends FormRequest
{
    use ValidatesCouponInput;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::enum(CouponType::class)],
            ...$this->valueRules(),
            'min_subtotal_cents' => $this->minSubtotalRules(),
            'coupon_id' => ['nullable', 'integer'],
        ];
    }

    public function discount(): Discount
    {
        $type = $this->enum('type', CouponType::class);
        $field = match ($type) {
            CouponType::Fixed => 'amount_cents',
            CouponType::Percentage => 'percent_bps',
        };

        return new Discount($type, (int) $this->validated($field));
    }

    public function minSubtotalCents(): ?int
    {
        $cents = $this->validated('min_subtotal_cents');

        return $cents === null ? null : (int) $cents;
    }

    public function couponId(): ?int
    {
        $id = $this->validated('coupon_id');

        return $id === null ? null : (int) $id;
    }
}
