<?php

namespace App\Domain\Orders\Enums;

/**
 * The order status axis (data-model.md §Order status axis). Mirrors the
 * `orders_status_transition_guard` trigger exactly; `expired` and `cancelled` are terminal.
 */
enum OrderStatus: string
{
    case PendingPayment = 'pending_payment';
    case Confirmed = 'confirmed';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::PendingPayment => in_array($next, [self::Confirmed, self::Expired, self::Cancelled], true),
            self::Confirmed => $next === self::Cancelled,
            self::Expired, self::Cancelled => false,
        };
    }
}
