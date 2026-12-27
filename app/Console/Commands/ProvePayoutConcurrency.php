<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\MakesProofPaidOrders;
use App\Console\Commands\Concerns\RacesClientProcesses;
use App\Console\Commands\Concerns\UsesProofDatabase;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Actions\RecordVendorPayout;
use App\Domain\Ledger\Data\NewPayout;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Ledger\Queries\StoreBalance;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Support\ApiException;
use Illuminate\Console\Command;

/**
 * Proves with real parallel processes that recording a payout holds up against a second payout of the
 * same store and against a cancellation that takes money back: one payout for one total seen, no payout
 * of money a cancel already took, a balance below zero by exactly the share when the payout came first,
 * and no deadlock. A test inside a transaction cannot show that.
 *
 * Like `orders:prove-concurrency` it works only in `{database}_concurrency`, which it creates and wipes
 * on every run. For each race the parent holds the store's row, which both clients need, starts them one
 * after the other until each waits for a lock, and lets go. The same command runs again as each client
 * (`--client`, `--order`, `--amount`, set only by the parent run). Jobs go to the proof database's queue,
 * which nothing works.
 */
class ProvePayoutConcurrency extends Command
{
    use MakesProofPaidOrders;
    use RacesClientProcesses;
    use UsesProofDatabase;

    private const string StoreRow = 'SELECT id FROM stores WHERE id = ? FOR UPDATE';

    /**
     * What a proof order credits its store: the factory's total of 12900 less its fee of 500.
     */
    private const int ShareCents = 12400;

    protected $signature = 'payouts:prove-concurrency
        {--client= : Internal: run as one client that takes this action}
        {--order= : Internal: the paid order whose store the client acts on}
        {--amount= : Internal: the cents a paying client pays}';

    protected $description = 'Prove that recording a payout holds up against payouts and cancellations made at the same time';

    public function handle(): int
    {
        if ($this->isRefusedInProduction()) {
            return self::FAILURE;
        }

        $this->keepJobsAndCacheInThisRun();

        if ($this->option('client') !== null) {
            $this->useProofDatabase();
            $order = Order::query()->findOrFail($this->option('order'));

            return $this->answerAsClient(fn () => $this->takeAction($this->option('client'), $order));
        }

        $this->startWithEmptyProofDatabase();
        // No money is held back, so a sale can be paid out at once.
        config(['commerce.vendor_funds_hold_days' => 0]);

        return $this->prove();
    }

    private function prove(): int
    {
        $rows = array_map(fn (array $race): array => $this->tableRowFor($race), $this->races());

        return $this->reportRaces(['In line for the store\'s row', 'Each payout', 'Answers', 'Payouts, payout debits, refund debits', 'Available after', 'Proven'], $rows);
    }

    /**
     * Each race: what a payout in it pays, each client's action and expected answer in the order they
     * queue, and what must be left behind.
     *
     * @return list<array{int, list<array{string, string}>, array<string, int>}>
     */
    private function races(): array
    {
        $leftBehind = fn (int $payouts, int $refundDebits, int $availableCents): array => [
            'payouts' => $payouts, 'payout debits' => $payouts, 'refund debits' => $refundDebits, 'available' => $availableCents,
        ];
        // Small enough to be paid twice, so only the total seen can stop the second payout.
        $part = intdiv(self::ShareCents, 4);

        return [
            [$part, [['pay-out', 'ok'], ['pay-out', 'PAYOUTS_CHANGED']], $leftBehind(1, 0, self::ShareCents - $part)],
            [self::ShareCents, [['cancel', 'ok'], ['pay-out', 'INSUFFICIENT_BALANCE']], $leftBehind(0, 1, 0)],
            [self::ShareCents, [['pay-out', 'ok'], ['cancel', 'ok']], $leftBehind(1, 1, -self::ShareCents)],
        ];
    }

    /**
     * @param  array{int, list<array{string, string}>, array<string, int>}  $race
     * @return list<string> one table row
     */
    private function tableRowFor(array $race): array
    {
        [$amountCents, $clients, $expected] = $race;
        $actions = array_column($clients, 0);
        $order = $this->makePaidOrder();

        $answers = $this->answersFromRace(self::StoreRow, $order->store_id, array_map(
            fn (string $action): array => ["--client={$action}", "--order={$order->id}", "--amount={$amountCents}"],
            $actions,
        ));
        $left = $this->leftBehind($order);
        $isProven = $answers === array_column($clients, 1) && $left === $expected;

        return [
            implode(' then ', $actions),
            (string) $amountCents,
            implode(', ', $answers),
            "{$left['payouts']}, {$left['payout debits']}, {$left['refund debits']}",
            (string) $left['available'],
            $isProven ? 'yes' : 'NO',
        ];
    }

    /**
     * @return array<string, int> in the order races() lists it
     */
    private function leftBehind(Order $order): array
    {
        $entryCount = fn (LedgerEntryType $type): int => VendorLedgerEntry::query()->where('store_id', $order->store_id)->where('type', $type)->count();

        return [
            'payouts' => VendorPayout::query()->where('store_id', $order->store_id)->count(),
            'payout debits' => $entryCount(LedgerEntryType::PayoutDebit),
            'refund debits' => $entryCount(LedgerEntryType::RefundDebit),
            'available' => $this->laravel->make(StoreBalance::class)->handle($order->store)->availableCents,
        ];
    }

    /**
     * @throws ApiException
     */
    private function takeAction(string $action, Order $order): void
    {
        match ($action) {
            // Each paying client is an admin of its own, who saw a store that was never paid.
            'pay-out' => $this->laravel->make(RecordVendorPayout::class)->handle(
                $order->store,
                new NewPayout((int) $this->option('amount'), paidOutCentsSeen: 0),
                User::factory()->platformAdmin()->create(),
            ),
            'cancel' => $this->laravel->make(CancelPaidOrder::class)->handle($order, OrderActorType::Vendor, $order->store->owner_id),
        };
    }
}
