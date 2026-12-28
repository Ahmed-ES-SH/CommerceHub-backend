<?php

namespace App\Support;

/**
 * Stable error codes of the unified API error format (contracts/README.md §Error shape, FR-043).
 * A new code is added to the contract first, then here; codes are never invented ad hoc.
 */
enum ErrorCode: string
{
    case Unauthenticated = 'UNAUTHENTICATED';
    case Forbidden = 'FORBIDDEN';
    case BffRequired = 'BFF_REQUIRED';
    case DemoReadOnly = 'DEMO_READ_ONLY';
    case DemoRestricted = 'DEMO_RESTRICTED';
    case StoreNotWritable = 'STORE_NOT_WRITABLE';
    case NotFound = 'NOT_FOUND';
    case StoreUnavailable = 'STORE_UNAVAILABLE';
    case OrderAlreadyPaid = 'ORDER_ALREADY_PAID';
    case OrderNotCancellable = 'ORDER_NOT_CANCELLABLE';
    case IllegalTransition = 'ILLEGAL_TRANSITION';
    case StoreChanged = 'STORE_CHANGED';
    case StoreHasHistory = 'STORE_HAS_HISTORY';
    case CategoryInUse = 'CATEGORY_IN_USE';
    case ProductInOrders = 'PRODUCT_IN_ORDERS';
    case StockChanged = 'STOCK_CHANGED';
    case ProductBusy = 'PRODUCT_BUSY';
    case PayoutsChanged = 'PAYOUTS_CHANGED';
    case PageChanged = 'PAGE_CHANGED';
    case InsufficientBalance = 'INSUFFICIENT_BALANCE';
    case ValidationFailed = 'VALIDATION_FAILED';
    case CodeInvalid = 'CODE_INVALID';
    case CodeExpired = 'CODE_EXPIRED';
    case InsufficientStock = 'INSUFFICIENT_STOCK';
    case CartEmpty = 'CART_EMPTY';
    case CouponInvalid = 'COUPON_INVALID';
    case CouponAlreadyUsed = 'COUPON_ALREADY_USED';
    case CouponCodeTaken = 'COUPON_CODE_TAKEN';
    case CouponLimitTooLow = 'COUPON_LIMIT_TOO_LOW';
    case StoreAlreadyExists = 'STORE_ALREADY_EXISTS';
    case TooManyRequests = 'TOO_MANY_REQUESTS';
    case ResubmitLimitReached = 'RESUBMIT_LIMIT_REACHED';
    case PaymentProviderUnavailable = 'PAYMENT_PROVIDER_UNAVAILABLE';

    public function httpStatus(): int
    {
        return match ($this) {
            self::Unauthenticated => 401,
            self::Forbidden, self::BffRequired, self::DemoReadOnly, self::DemoRestricted, self::StoreNotWritable => 403,
            self::NotFound, self::StoreUnavailable => 404,
            self::OrderAlreadyPaid, self::OrderNotCancellable, self::IllegalTransition, self::StoreChanged,
            self::CategoryInUse, self::StoreHasHistory, self::ProductInOrders, self::StockChanged,
            self::ProductBusy, self::PayoutsChanged, self::PageChanged, self::CouponCodeTaken => 409,
            self::ValidationFailed, self::CodeInvalid, self::CodeExpired, self::InsufficientStock, self::InsufficientBalance, self::CartEmpty, self::CouponInvalid,
            self::CouponAlreadyUsed, self::CouponLimitTooLow, self::StoreAlreadyExists => 422,
            self::TooManyRequests, self::ResubmitLimitReached => 429,
            self::PaymentProviderUnavailable => 502,
        };
    }
}
