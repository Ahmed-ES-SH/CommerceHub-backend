<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\UsesProofDatabase;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Checkout\Actions\StartCheckout;
use App\Domain\Inventory\Actions\AdjustProductStock;
use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Inventory\Actions\CommitStock;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Actions\AdvanceFulfillment;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Proves with real parallel processes that cancelling a paid order holds up against a second request for
 * the order and against other changes of the same stock: one winner, one restock, one debit, one refund
 * job, stock that adds up, and no deadlock. A test inside a transaction cannot show that.
 *
 * Like `checkout:prove-concurrency` it works only in `{database}_concurrency`, which it creates and wipes
 * on every run. For each race the parent holds the row that both clients need, starts them one after the
 * other until each waits for a lock, and lets go. So both are certainly under way at once, and every race
 * is run with either of the two first in line. The same command runs again as each client (`--client`,
 * `--order`, set only by the parent run). Jobs go to the proof database's queue, which nothing works, and
 * Stripe is faked.
 */
class ProveCancellationConcurrency extends Command
{
    use UsesProofDatabase;

    private const int ClientTimeoutSeconds = 30;

    private const int StartingStock = 5;

    private const int OrderedQuantity = 2;

    private const int StockChange = 4;

    private const string OrderRow = 'SELECT id FROM orders WHERE id = ? FOR UPDATE';

    private const string FirstVariantRow = 'SELECT id FROM product_variants WHERE id = ? FOR NO KEY UPDATE';

    protected $signature = 'orders:prove-concurrency
        {--client= : Internal: run as one client that takes this action}
        {--order= : Internal: the paid order the client acts on}';

    protected $description = 'Prove that cancelling an order holds up against requests made at the same time';

    public function handle(): int
    {
        if ($this->isRefusedInProduction()) {
            return self::FAILURE;
        }

        // Jobs and cache entries stay with this run: a shared worker would act on another database's ids.
        config([
            'queue.default' => 'database',
            'queue.connections.database.connection' => config('database.default'),
            'cache.default' => 'array',
        ]);

        if ($this->option('client') !== null) {
            $this->useProofDatabase();

            return $this->runAsClient($this->option('client'), Order::query()->findOrFail($this->option('order')));
        }

        $this->startWithEmptyProofDatabase();

        return $this->prove();
    }

    private function prove(): int
    {
        $rows = array_map(fn (array $race): array => $this->tableRowFor($race), $this->races());
        $this->table(['In line for the same row', 'Answers', 'Order', 'Cancelled by', 'Restocks, debits, refund jobs', 'On hand; reserved', 'Proven'], $rows);

        $unproven = count(array_filter($rows, fn (array $row): bool => end($row) === 'NO'));

        if ($unproven > 0) {
            $this->error("Not proven: {$unproven} race(s) ended differently than they must.");

            return self::FAILURE;
        }

        $this->info('Proven: '.count($rows).' races of two parallel processes, each with the one expected result and no deadlock.');

        return self::SUCCESS;
    }

    /**
     * Each race: the row both clients wait for, each client's action and expected answer in the order they
     * queue, and what must be left behind.
     *
     * @return list<array{string, list<array{string, string}>, array<string, int|string>}>
     */
    private function races(): array
    {
        $cancelledBy = fn (OrderStatusReason $reason): array => [
            'order' => 'cancelled, refund_pending, unfulfilled', 'cancelled by' => $reason->value, 'history rows added' => 2,
            'restocks' => 2, 'debits' => 1, 'refund jobs' => 1, 'on hand' => '5,5', 'reserved' => '0,0',
        ];
        $byShopper = $cancelledBy(OrderStatusReason::CustomerCancelled);
        $bySeller = $cancelledBy(OrderStatusReason::VendorCancelled);
        $processing = [
            'order' => 'confirmed, paid, processing', 'cancelled by' => '-', 'history rows added' => 1,
            'restocks' => 0, 'debits' => 0, 'refund jobs' => 0, 'on hand' => '3,3', 'reserved' => '0,0',
        ];
        $refused = 'ORDER_NOT_CANCELLABLE';

        return [
            [self::OrderRow, [['cancel:customer', 'ok'], ['start-processing', 'ILLEGAL_TRANSITION']], $byShopper],
            [self::OrderRow, [['start-processing', 'ok'], ['cancel:customer', $refused]], $processing],
            [self::OrderRow, [['cancel:customer', 'ok'], ['cancel:customer', 'ok']], $byShopper],
            [self::OrderRow, [['cancel:customer', 'ok'], ['cancel:vendor', $refused]], $byShopper],
            [self::OrderRow, [['cancel:vendor', 'ok'], ['cancel:customer', $refused]], $bySeller],
            [self::OrderRow, [['cancel:admin', 'ok'], ['cancel:vendor', $refused]], $cancelledBy(OrderStatusReason::AdminCancelled)],
            [self::FirstVariantRow, [['cancel:vendor', 'ok'], ['change-product-stock', 'STOCK_CHANGED']], $bySeller],
            [self::FirstVariantRow, [['change-product-stock', 'ok'], ['cancel:vendor', 'ok']], [...$bySeller, 'on hand' => '9,9']],
            [self::FirstVariantRow, [['cancel:vendor', 'ok'], ['change-variant-stock', 'ok']], [...$bySeller, 'on hand' => '9,5']],
            [self::FirstVariantRow, [['change-variant-stock', 'ok'], ['cancel:vendor', 'ok']], [...$bySeller, 'on hand' => '9,5']],
            [self::FirstVariantRow, [['cancel:customer', 'ok'], ['checkout', 'ok']], [...$byShopper, 'reserved' => '1,1']],
            [self::FirstVariantRow, [['checkout', 'ok'], ['cancel:customer', 'ok']], [...$byShopper, 'reserved' => '1,1']],
        ];
    }

    /**
     * @param  array{string, list<array{string, string}>, array<string, int|string>}  $race
     * @return list<string> one table row
     */
    private function tableRowFor(array $race): array
    {
        [$rowLock, $clients, $expected] = $race;
        $actions = array_column($clients, 0);
        $order = $this->paidOrder();
        DB::table('jobs')->delete();
        $historyRows = $order->statusChanges()->count();

        $answers = $this->answersFromRace($order, $actions, $rowLock);
        $left = $this->leftBehind($order, $historyRows);
        $isProven = $answers === array_column($clients, 1) && $left === $expected;

        return [
            implode(' then ', $actions),
            implode(', ', $answers),
            "{$left['order']} (+{$left['history rows added']} history)",
            $left['cancelled by'],
            "{$left['restocks']}, {$left['debits']}, {$left['refund jobs']}",
            "{$left['on hand']}; {$left['reserved']}",
            $isProven ? 'yes' : 'NO',
        ];
    }

    /**
     * A paid order for two units of each of two variants, made the way a payment makes it: 3 of each
     * are left and the store is credited.
     */
    private function paidOrder(): Order
    {
        $store = Store::factory()->sellable()->create();
        $variants = ProductVariant::factory()
            ->count(2)
            ->for(Product::factory()->for($store)->active()->create())
            ->withStock(self::StartingStock)
            ->sequence(...array_map(
                fn (array $attributes): array => ['attributes' => $attributes, 'options_signature' => OptionsSignature::from($attributes)],
                [['Size' => 'S'], ['Size' => 'M']],
            ))
            ->create();
        $order = Order::factory()->for($store)->create(['stripe_payment_intent_id' => 'pi_proof_'.Str::random(16)]);

        foreach ($variants as $variant) {
            OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => self::OrderedQuantity]);
        }

        DB::transaction(function () use ($order): void {
            $this->laravel->make(ReserveStock::class)->handle($order);
            $this->laravel->make(CommitStock::class)->handle($order);
            $this->laravel->make(TransitionOrder::class)->handle($order, new OrderTransition(
                status: OrderStatus::Confirmed,
                paymentStatus: PaymentStatus::Paid,
                actorType: OrderActorType::Stripe,
            ));
            $this->laravel->make(RecordSaleCredit::class)->handle($order);
        });

        $this->fillNextCart($order, $variants->reverse());

        return $order;
    }

    /**
     * The shopper's next cart holds the same items, added the other way round than the order locks them.
     *
     * @param  Collection<int, ProductVariant>  $variants
     */
    private function fillNextCart(Order $order, Collection $variants): void
    {
        foreach ($variants as $variant) {
            CartItem::factory()->create(['user_id' => $order->user_id, 'variant_id' => $variant->id]);
        }
    }

    /**
     * Holds the row, lines the clients up for it in the given order, then lets go.
     *
     * @param  list<string>  $actions
     * @return list<string> what each client answered
     */
    private function answersFromRace(Order $order, array $actions, string $rowLock): array
    {
        $processes = [];
        DB::beginTransaction();

        try {
            DB::select($rowLock, [$rowLock === self::OrderRow ? $order->id : $order->items()->min('variant_id')]);

            foreach ($actions as $action) {
                $processes[] = Process::timeout(self::ClientTimeoutSeconds)->start([
                    PHP_BINARY, base_path('artisan'), 'orders:prove-concurrency', "--client={$action}", "--order={$order->id}",
                ]);
                $this->waitUntilAllWaitForALock($processes);
            }
        } finally {
            DB::commit();
        }

        return array_map(function (InvokedProcess $process): string {
            $finished = $process->wait();

            // The start of a crash report names the error; the rest would bury the table.
            return $finished->successful()
                ? trim($finished->output())
                : 'error: '.Str::limit(Str::squish($finished->errorOutput().$finished->output()), 120);
        }, $processes);
    }

    /**
     * @param  list<InvokedProcess>  $processes
     */
    private function waitUntilAllWaitForALock(array $processes): void
    {
        $deadline = now()->addSeconds(self::ClientTimeoutSeconds);

        while ($this->waitingClientCount() < count($processes)) {
            $stopped = collect($processes)->first(fn (InvokedProcess $process): bool => ! $process->running());

            if ($stopped !== null || now()->greaterThan($deadline)) {
                $finished = $stopped?->wait();

                throw new RuntimeException('A client never reached the row: '.$finished?->errorOutput().$finished?->output());
            }

            Sleep::for(20)->milliseconds();
        }
    }

    private function waitingClientCount(): int
    {
        // Inside a transaction, the activity view is otherwise read only once.
        DB::select('SELECT pg_stat_clear_snapshot()');

        return DB::table('pg_stat_activity')
            ->whereRaw('datname = current_database()')
            ->where('wait_event_type', 'Lock')
            ->count();
    }

    /**
     * @return array<string, int|string> in the order races() lists it
     */
    private function leftBehind(Order $order, int $historyRowsBefore): array
    {
        $order->refresh();
        $variants = ProductVariant::query()->whereIn('id', $order->items()->select('variant_id'))->orderBy('id')->get();

        return [
            'order' => "{$order->status->value}, {$order->payment_status->value}, {$order->fulfillment_status->value}",
            'cancelled by' => $order->statusChanges()->whereNotNull('reason')->first()?->reason->value ?? '-',
            'history rows added' => $order->statusChanges()->count() - $historyRowsBefore,
            'restocks' => InventoryMovement::query()->where('order_id', $order->id)->where('type', InventoryMovementType::Restock)->count(),
            'debits' => VendorLedgerEntry::query()->where('order_id', $order->id)->where('type', LedgerEntryType::RefundDebit)->count(),
            'refund jobs' => DB::table('jobs')->where('payload', 'like', '%'.class_basename(RefundOrder::class).'%')->count(),
            'on hand' => $variants->implode('on_hand', ','),
            'reserved' => $variants->implode('reserved', ','),
        ];
    }

    /**
     * One client: takes its action once and prints the answer, `ok` or the error code.
     */
    private function runAsClient(string $action, Order $order): int
    {
        try {
            $this->takeAction($action, $order);
            $this->line('ok');
        } catch (ApiException $exception) {
            $this->line($exception->errorCode->value);
        }

        return self::SUCCESS;
    }

    /**
     * @throws ApiException
     */
    private function takeAction(string $action, Order $order): void
    {
        $store = Store::query()->findOrFail($order->store_id);

        match ($action) {
            'cancel:customer', 'cancel:vendor', 'cancel:admin' => $this->laravel->make(CancelPaidOrder::class)->handle(
                $order,
                OrderActorType::from(Str::after($action, ':')),
                $action === 'cancel:customer' ? $order->user_id : $store->owner_id,
            ),
            'start-processing' => $this->laravel->make(AdvanceFulfillment::class)->handle($order, FulfillmentStatus::Processing, $store->owner_id),
            'change-product-stock' => $this->changeProductStock($order, $store),
            'change-variant-stock' => $this->laravel->make(AdjustStock::class)->handle(
                ProductVariant::query()->findOrFail($order->items()->min('variant_id')),
                self::StockChange,
                'Concurrency proof',
                $store->owner,
            ),
            'checkout' => $this->checkOut($order, $store),
        };
    }

    private function changeProductStock(Order $order, Store $store): void
    {
        $variants = ProductVariant::query()->whereIn('id', $order->items()->select('variant_id'))->orderByDesc('id')->get();
        $changes = $variants->mapWithKeys(fn (ProductVariant $variant): array => [
            $variant->id => ['delta' => self::StockChange, 'on_hand_seen' => $variant->on_hand],
        ])->all();

        $this->laravel->make(AdjustProductStock::class)->handle($variants->first()->product()->sole(), $store, $store->owner, $changes, 'Concurrency proof');
    }

    private function checkOut(Order $order, Store $store): void
    {
        $this->fakeStripeForCheckout();

        $this->laravel->make(StartCheckout::class)->handle($order->user, $store, $this->proofShippingAddress(), locale: 'en');
    }
}
