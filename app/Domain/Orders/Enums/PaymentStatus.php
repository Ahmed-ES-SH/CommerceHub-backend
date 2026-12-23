<?php

namespace App\Domain\Orders\Enums;

/**
 * The payment axis (data-model.md §Payment status axis). `failed → paid` exists only for the
 * auto-refund path, where a payment arrives for an order whose async payment had failed.
 * `refunded → refund_failed` exists because a bank can return a refund that Stripe reported as succeeded.
 */
enum PaymentStatus: string
{
    case Unpaid = 'unpaid';
    case Paid = 'paid';
    case Failed = 'failed';
    case RefundPending = 'refund_pending';
    case Refunded = 'refunded';
    case RefundFailed = 'refund_failed';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Unpaid => in_array($next, [self::Paid, self::Failed], true),
            self::Failed => $next === self::Paid,
            self::Paid => $next === self::RefundPending,
            self::RefundPending => in_array($next, [self::Refunded, self::RefundFailed], true),
            self::Refunded => $next === self::RefundFailed,
            self::RefundFailed => false,
        };
    }
}
