<?php

namespace App\Domain\Ledger\Enums;

/**
 * How the seller can sort the ledger history (contracts/vendor.md §History). Without a sort the
 * newest entry comes first.
 */
enum LedgerSort: string
{
    case Oldest = 'oldest';
    case Highest = 'highest';
    case Lowest = 'lowest';
}
