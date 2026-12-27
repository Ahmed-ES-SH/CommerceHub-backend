<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\MakesProofPaidOrders;
use App\Console\Commands\Concerns\RacesClientProcesses;
use App\Console\Commands\Concerns\UsesProofDatabase;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Checkout\Actions\StartCheckout;
use App\Domain\Inventory\Actions\AdjustProductStock;
use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Actions\AdvanceFulfillment;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
    use MakesProofPaidOrders;
    use RacesClientProcesses;
    use UsesProofDatabase;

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

        $this->keepJobsAndCacheInThisRun();

        if ($this->option('client') !== null) {
            $this->useProofDatabase();
            $order = Order::query()->findOrFail($this->option('order'));

            return $this->answerAsClient(fn () => $this->takeAction($this->option('client'), $order));
        }

        $this->startWithEmptyProofDatabase();

        return $this->prove();
    }

    private function prove(): int
    {
        $rows = array_map(fn (array $race): array => $this->tableRowFor($race), $this->races());

        return $this->reportRaces(['In line for the same row', 'Answers', 'Order', 'Cancelled by', 'Restocks, debits, refund jobs', 'On hand; reserved', 'Proven'], $rows);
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
        $order = $this->makePaidOrder();
        $this->fillNextCart($order);
        DB::table('jobs')->delete();
        $historyRows = $order->statusChanges()->count();

        $rowId = $rowLock === self::OrderRow ? $order->id : (int) $order->items()->min('variant_id');
        $answers = $this->answersFromRace($rowLock, $rowId, array_map(
            fn (string $action): array => ["--client={$action}", "--order={$order->id}"],
            $actions,
        ));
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
     * The shopper's next cart holds the same items, added the other way round than the order locks them.
     */
    private function fillNextCart(Order $order): void
    {
        foreach ($order->items()->orderByDesc('variant_id')->pluck('variant_id') as $variantId) {
            CartItem::factory()->create(['user_id' => $order->user_id, 'variant_id' => $variantId]);
        }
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
