<?php

namespace App\Domain\Orders\Enums;

/**
 * The tabs of the shopper's order list (contracts/customer.md §Order list). Every order is in one.
 */
enum OrderGroup: string
{
    case Waiting = 'waiting';
    case OnTheWay = 'on_the_way';
    case Delivered = 'delivered';
    case Closed = 'closed';
}
