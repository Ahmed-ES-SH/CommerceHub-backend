<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Demo\Data\DemoRestoration;
use App\Domain\Ledger\Actions\RecordVendorPayout;
use App\Domain\Ledger\Data\NewPayout;

/**
 * Records the one sample payout: everything that was available on its day. Runs after the orders,
 * whose ledger entries it pays out.
 */
class SeedDemoPayout
{
    public function __construct(private readonly RecordVendorPayout $recordVendorPayout) {}

    /**
     * @param  array{days_ago: int, reference: string, note: string}  $payout  as in the data file
     */
    public function handle(DemoRestoration $demo, array $payout): void
    {
        $paidAt = $demo->now->subDays($payout['days_ago']);
        $availableThen = (int) $demo->store->ledgerEntries()->where('available_at', '<=', $paidAt)->sum('amount_cents');

        $recorded = $this->recordVendorPayout->handle(
            $demo->store,
            new NewPayout($availableThen, paidOutCentsSeen: 0, reference: $payout['reference'], note: $payout['note']),
            $demo->people['admin'],
        );

        $recorded->forceFill(['paid_at' => $paidAt, 'created_at' => $paidAt, 'updated_at' => $paidAt])->save();
        $recorded->ledgerEntry()->update(['available_at' => $paidAt, 'created_at' => $paidAt]);
    }
}
