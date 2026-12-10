<?php

namespace App\Domain\Ledger\Data;

use Illuminate\Support\Carbon;

/**
 * A store's computed balance: what is available now, what is still on hold, and when the
 * next amount is released (data-model.md §VendorLedgerEntry).
 */
final readonly class BalanceSummary
{
    public function __construct(
        public int $availableCents,
        public int $pendingCents,
        public ?Carbon $nextAvailableAt,
    ) {}
}
