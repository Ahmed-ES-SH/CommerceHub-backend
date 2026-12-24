<?php

namespace App\Domain\Orders\Enums;

/**
 * How the seller and the admin can sort their order lists (contracts/vendor.md §Order list).
 * Without a sort the newest order comes first.
 */
enum OrderSort: string
{
    case Oldest = 'oldest';
    case Highest = 'highest';
    case Lowest = 'lowest';
}
