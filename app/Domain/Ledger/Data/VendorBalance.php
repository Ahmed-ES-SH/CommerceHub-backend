<?php

namespace App\Domain\Ledger\Data;

use App\Domain\Ledger\Models\VendorLedgerEntry;
use Illuminate\Database\Eloquent\Collection;

/**
 * A seller's balance and what it is made of (contracts/vendor.md §Balance).
 */
final readonly class VendorBalance
{
    /**
     * @param  list<array{date: string, amount_cents: int}>  $releaseDays
     * @param  Collection<int, VendorLedgerEntry>  $owedRefunds  each with its `order_number`
     */
    public function __construct(
        public BalanceSummary $summary,
        public int $customersPaidCents,
        public int $ordersCount,
        public int $platformFeeCents,
        public int $paidOutCents,
        public int $payoutsCount,
        public array $releaseDays,
        public Collection $owedRefunds,
    ) {}

    public function balanceCents(): int
    {
        return $this->summary->availableCents + $this->summary->pendingCents;
    }

    /**
     * What is on hold beyond the listed release days.
     */
    public function laterCents(): int
    {
        return $this->summary->pendingCents - array_sum(array_column($this->releaseDays, 'amount_cents'));
    }
}
