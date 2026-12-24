<?php

namespace App\Domain\Ledger\Data;

/**
 * A payout an admin asks to record (contracts/admin.md §Recording a payout).
 */
final readonly class NewPayout
{
    /**
     * @param  int  $paidOutCentsSeen  the store's total paid out that the admin saw
     */
    public function __construct(
        public int $amountCents,
        public int $paidOutCentsSeen,
        public ?string $reference = null,
        public ?string $note = null,
    ) {}
}
