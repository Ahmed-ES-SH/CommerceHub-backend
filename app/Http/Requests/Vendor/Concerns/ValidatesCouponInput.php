<?php

namespace App\Http\Requests\Vendor\Concerns;

use App\Domain\Coupons\Enums\CouponType;
use App\Domain\Coupons\Support\CouponLimits;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Coupon rules shared by the vendor's requests (contracts/vendor.md §Adding a coupon).
 */
trait ValidatesCouponInput
{
    /** ISO-8601 with `Z` or an offset, with no fraction of a second, three digits of it or six. */
    private const string TIME_FORMATS = 'Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.uP,Y-m-d\TH:i:s.up';

    /**
     * The value field of the `type` in the input is required and the other one must be empty. The
     * rules are declared for both, so the API docs list both.
     *
     * @return array<string, list<string>>
     */
    protected function valueRules(): array
    {
        $fixed = CouponType::Fixed->value;
        $percentage = CouponType::Percentage->value;

        return [
            'amount_cents' => ['nullable', "required_if:type,{$fixed}", "prohibited_if:type,{$percentage}", 'integer', 'min:1', 'max:'.CouponLimits::MAX_AMOUNT_CENTS],
            'percent_bps' => ['nullable', "required_if:type,{$percentage}", "prohibited_if:type,{$fixed}", 'integer', 'min:1', 'max:'.CouponLimits::MAX_PERCENT_BPS],
        ];
    }

    /** @return list<string> */
    protected function minSubtotalRules(): array
    {
        return ['nullable', 'integer', 'min:0', 'max:'.CouponLimits::MAX_AMOUNT_CENTS];
    }

    /**
     * The optional terms of a saved coupon; each may be null.
     *
     * @return array<string, list<mixed>>
     */
    protected function termRules(): array
    {
        return [
            'min_subtotal_cents' => $this->minSubtotalRules(),
            'starts_at' => $this->timeRules(),
            'expires_at' => $this->timeRules(),
            'usage_limit' => ['nullable', 'integer', 'min:1', 'max:'.CouponLimits::MAX_USAGE_LIMIT],
        ];
    }

    /**
     * The validated values as they are saved: the times in UTC, without the fraction of a second.
     *
     * @return array<string, mixed>
     */
    public function couponAttributes(): array
    {
        $attributes = $this->validated();

        foreach (['starts_at', 'expires_at'] as $field) {
            if (isset($attributes[$field])) {
                $attributes[$field] = CarbonImmutable::parse($attributes[$field])->utc()->startOfSecond();
            }
        }

        return $attributes;
    }

    /** @return list<mixed> */
    private function timeRules(): array
    {
        return ['bail', 'nullable', 'date_format:'.self::TIME_FORMATS, function (string $attribute, string $value, Closure $fail): void {
            $year = CarbonImmutable::parse($value)->utc()->year;

            if ($year < 2000 || $year > 9999) {
                $fail("The {$attribute} field must be in the years 2000 to 9999.");
            }
        }];
    }
}
