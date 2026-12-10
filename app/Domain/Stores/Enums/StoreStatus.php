<?php

namespace App\Domain\Stores\Enums;

/**
 * The store lifecycle (data-model.md §Store status machine). Mirrors
 * `store_status_history_transition_check`; ChangeStoreStatus is its only writer.
 */
enum StoreStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case Suspended = 'suspended';
    case Rejected = 'rejected';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Active, self::Rejected], true),
            self::Rejected => $next === self::Pending,
            self::Active => $next === self::Suspended,
            self::Suspended => $next === self::Active,
        };
    }
}
