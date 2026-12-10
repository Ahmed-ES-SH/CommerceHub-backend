<?php

namespace App\Domain\Orders\Enums;

/**
 * Who caused an order or inventory change (`data-model.md` `OrderStatusChange.actor_type`).
 * `system` and `stripe` changes never carry an actor id (DB `order_status_history_actor_check`).
 */
enum OrderActorType: string
{
    case Customer = 'customer';
    case Vendor = 'vendor';
    case Admin = 'admin';
    case System = 'system';
    case Stripe = 'stripe';

    public function isAutomated(): bool
    {
        return $this === self::System || $this === self::Stripe;
    }
}
