<?php

namespace App\Domain\Orders\Enums;

/**
 * Why an order left `pending_payment` or `confirmed` without a normal payment
 * (data-model.md §Order status axis; `order_status_history.reason` CHECK).
 */
enum OrderStatusReason: string
{
    case SessionExpired = 'SESSION_EXPIRED';
    case AsyncPaymentFailed = 'ASYNC_PAYMENT_FAILED';
    case CustomerAbandoned = 'CUSTOMER_ABANDONED';
    case StoreSuspended = 'STORE_SUSPENDED';
    case CustomerCancelled = 'CUSTOMER_CANCELLED';
    case VendorCancelled = 'VENDOR_CANCELLED';
    case AdminCancelled = 'ADMIN_CANCELLED';
    case AmountMismatch = 'AMOUNT_MISMATCH';
    case OrderNotPayable = 'ORDER_NOT_PAYABLE';
}
