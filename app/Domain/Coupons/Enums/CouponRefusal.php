<?php

namespace App\Domain\Coupons\Enums;

/**
 * Why a code is refused (contracts/customer.md §Coupons at checkout). The cases are listed in the
 * order in which they are checked; the first that fits is the answer.
 */
enum CouponRefusal: string
{
    case NotValid = 'not_valid';
    case Expired = 'expired';
    case Used = 'used';
    case Limit = 'limit';
    case Minimum = 'minimum';
}
