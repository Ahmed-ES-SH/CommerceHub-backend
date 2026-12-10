<?php

namespace App\Domain\Stores\Enums;

/**
 * Who made a store status change (`store_status_history.actor_type`). `system` rows carry no actor id.
 */
enum StoreActorType: string
{
    case Vendor = 'vendor';
    case Admin = 'admin';
    case System = 'system';
}
