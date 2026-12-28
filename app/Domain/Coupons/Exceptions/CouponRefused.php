<?php

namespace App\Domain\Coupons\Exceptions;

use App\Domain\Coupons\Enums\CouponRefusal;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Throwable;

/**
 * The code can't pay for this order. Rendered as `422 COUPON_ALREADY_USED` for a used coupon and as
 * `422 COUPON_INVALID` otherwise, with `details.reason`, and `details.min_subtotal_cents` for a
 * cart below the minimum.
 */
class CouponRefused extends ApiException
{
    public function __construct(
        public readonly CouponRefusal $reason,
        ?int $minSubtotalCents = null,
        ?Throwable $previous = null,
    ) {
        $details = ['reason' => $reason->value];

        if ($reason === CouponRefusal::Minimum) {
            $details['min_subtotal_cents'] = $minSubtotalCents;
        }

        parent::__construct(
            $reason === CouponRefusal::Used ? ErrorCode::CouponAlreadyUsed : ErrorCode::CouponInvalid,
            match ($reason) {
                CouponRefusal::NotValid => 'This coupon code is not valid.',
                CouponRefusal::Expired => 'This coupon has expired.',
                CouponRefusal::Used => 'You have already used this coupon.',
                CouponRefusal::Limit => 'This coupon has reached its usage limit.',
                CouponRefusal::Minimum => 'This coupon needs a larger subtotal.',
            },
            $details,
            $previous,
        );
    }
}
