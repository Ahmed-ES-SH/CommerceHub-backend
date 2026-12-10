<?php

namespace App\Domain\Orders\Enums;

/**
 * The fulfillment axis (data-model.md §Fulfillment axis): forward only, one step at a time.
 */
enum FulfillmentStatus: string
{
    case Unfulfilled = 'unfulfilled';
    case Processing = 'processing';
    case Shipped = 'shipped';
    case Delivered = 'delivered';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Unfulfilled => $next === self::Processing,
            self::Processing => $next === self::Shipped,
            self::Shipped => $next === self::Delivered,
            self::Delivered => false,
        };
    }
}
