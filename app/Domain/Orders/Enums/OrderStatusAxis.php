<?php

namespace App\Domain\Orders\Enums;

/**
 * The three independent axes of an order; each history row records one of them
 * (`data-model.md` `OrderStatusChange.axis`).
 */
enum OrderStatusAxis: string
{
    case Status = 'status';
    case PaymentStatus = 'payment_status';
    case FulfillmentStatus = 'fulfillment_status';
}
