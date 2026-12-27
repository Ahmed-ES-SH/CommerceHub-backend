<?php

namespace App\Console\Commands;

use App\Console\Commands\Concerns\UsesProofDatabase;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Support\OptionsSignature;
use App\Domain\Checkout\Actions\StartCheckout;
use App\Domain\Coupons\Exceptions\CouponRefused;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Exceptions\InsufficientStock;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Proves with real parallel processes that checkout never oversells (SC-002), that one shopper gets
 * one pending order per store (SC-003) and that a coupon never passes its limit (spec US10 AC4); a
 * test inside a transaction cannot show any of them (research R4). Stripe is faked.
 *
 * With `--coupon-limit` every client buys its own variant, so only the coupon's row makes them wait.
 *
 * It works in its own database, `{database}_concurrency`, which it creates and wipes on every run,
 * so the development and test databases are never touched. The same command runs again as each
 * client (`--shopper`, `--store`, `--coupon`, set only by the parent run). Clients wait on a
 * PostgreSQL advisory lock and are let go together.
 */
class ProveCheckoutConcurrency extends Command
{
    use UsesProofDatabase;

    private const int StartingGateLock = 4_202_002;

    private const int ClientTimeoutSeconds = 120;

    protected $signature = 'checkout:prove-concurrency
        {--clients=20 : Parallel checkout processes}
        {--stock=5 : Units in stock; each client buys one}
        {--same-user : Every client is the same shopper}
        {--coupon-limit= : All clients use one coupon with this many uses, each on its own variant}
        {--shopper= : Internal: run as one client for this user id}
        {--store= : Internal: the store the client checks out}
        {--coupon= : Internal: the code the client checks out with}';

    protected $description = 'Prove that parallel checkouts never oversell, never create two pending orders and never pass a coupon\'s limit';

    public function handle(): int
    {
        if ($this->isRefusedInProduction()) {
            return self::FAILURE;
        }

        if ($this->option('shopper') !== null) {
            $this->useProofDatabase();

            return $this->checkOutAsClient((int) $this->option('shopper'), (int) $this->option('store'), $this->option('coupon'));
        }

        $this->startWithEmptyProofDatabase();
        $couponLimit = $this->option('coupon-limit');

        return $this->prove(
            (int) $this->option('clients'),
            (int) $this->option('stock'),
            (bool) $this->option('same-user'),
            $couponLimit === null ? null : (int) $couponLimit,
        );
    }

    private function prove(int $clients, int $stock, bool $isSameUser, ?int $couponLimit): int
    {
        $store = Store::factory()->sellable()->create();
        $variants = $this->variants($store, $couponLimit === null ? 1 : $clients, $stock);
        $coupon = $couponLimit === null ? null : Coupon::factory()->for($store)->create(['usage_limit' => $couponLimit]);
        $results = $this->runClients($store, $this->shopperIds($variants, $clients, $isSameUser), $coupon?->code);

        $reserved = (int) ProductVariant::query()->where('store_id', $store->id)->sum('reserved');
        $pendingOrders = Order::query()->where('status', OrderStatus::PendingPayment)->count();
        $expected = $isSameUser
            ? ['created' => 1, 'reused' => $clients - 1]
            : $this->expectedOfDifferentShoppers($clients, $stock, $couponLimit);

        $this->table(['Clients', 'On hand per variant', 'Reserved', 'Pending orders', 'Coupon uses', 'Client results'], [[
            $clients, $stock, $reserved, $pendingOrders, $coupon?->refresh()->used_count ?? '-', $results->toJson(),
        ]]);

        $isProven = $results->sortKeys()->all() === collect($expected)->filter()->sortKeys()->all()
            && $pendingOrders === $expected['created']
            && $reserved === $expected['created']
            && ($coupon === null || $this->usesMatchOrders($coupon, $expected['created']));

        if (! $isProven) {
            $this->error('Not proven. Expected client results: '.json_encode(array_filter($expected)));

            return self::FAILURE;
        }

        $limit = $couponLimit === null ? "{$stock} unit(s)" : "a coupon with {$couponLimit} use(s)";
        $this->info("Proven: {$pendingOrders} pending order(s) for {$limit} and {$clients} parallel clients.");

        return self::SUCCESS;
    }

    /**
     * @return array<string, int> outcome => number of clients
     */
    private function expectedOfDifferentShoppers(int $clients, int $stock, ?int $couponLimit): array
    {
        $winners = min($couponLimit ?? $stock, $clients);
        $refusal = $couponLimit === null ? 'insufficient_stock' : 'coupon_limit';

        return ['created' => $winners, $refusal => $clients - $winners];
    }

    /**
     * Whether `used_count` is the number of the coupon's orders that aren't expired.
     */
    private function usesMatchOrders(Coupon $coupon, int $uses): bool
    {
        $orders = Order::query()->where('coupon_id', $coupon->id)->whereNot('status', OrderStatus::Expired)->count();

        return $coupon->used_count === $uses && $orders === $uses;
    }

    /**
     * @return Collection<int, ProductVariant>
     */
    private function variants(Store $store, int $count, int $stock): Collection
    {
        return ProductVariant::factory()
            ->count($count)
            ->for(Product::factory()->for($store)->active()->create())
            ->withStock($stock)
            ->sequence(fn (Sequence $sequence): array => [
                'attributes' => ['Unit' => (string) $sequence->index],
                'options_signature' => OptionsSignature::from(['Unit' => (string) $sequence->index]),
            ])
            ->create();
    }

    /**
     * @param  Collection<int, ProductVariant>  $variants
     * @return list<int> the shopper of each client, every one with one unit in the cart
     */
    private function shopperIds(Collection $variants, int $clients, bool $isSameUser): array
    {
        $shoppers = User::factory()->count($isSameUser ? 1 : $clients)->create();

        foreach ($shoppers as $index => $shopper) {
            CartItem::factory()->for($shopper)->create(['variant_id' => $variants[$index % $variants->count()]->id]);
        }

        return $isSameUser ? array_fill(0, $clients, $shoppers->sole()->id) : $shoppers->modelKeys();
    }

    /**
     * @param  list<int>  $shopperIds
     * @return SupportCollection<string, int> outcome => number of clients
     */
    private function runClients(Store $store, array $shopperIds, ?string $couponCode): SupportCollection
    {
        DB::select('SELECT pg_advisory_lock(?)', [self::StartingGateLock]);

        $processes = array_map(
            fn (int $shopperId): InvokedProcess => Process::timeout(self::ClientTimeoutSeconds)->start([
                PHP_BINARY, base_path('artisan'), 'checkout:prove-concurrency', "--shopper={$shopperId}", "--store={$store->id}",
                ...($couponCode === null ? [] : ["--coupon={$couponCode}"]),
            ]),
            $shopperIds,
        );

        $this->waitUntilAllClientsAreReady($processes);
        DB::select('SELECT pg_advisory_unlock(?)', [self::StartingGateLock]);

        return collect($processes)
            ->map(function (InvokedProcess $process): string {
                $result = $process->wait();

                return $result->successful() ? trim($result->output()) : 'error: '.trim($result->errorOutput().$result->output());
            })
            ->countBy();
    }

    /**
     * @param  list<InvokedProcess>  $processes
     */
    private function waitUntilAllClientsAreReady(array $processes): void
    {
        $deadline = now()->addSeconds(self::ClientTimeoutSeconds);

        while ($this->waitingClientCount() < count($processes)) {
            if (now()->greaterThan($deadline) || collect($processes)->contains(fn (InvokedProcess $process): bool => ! $process->running())) {
                throw new RuntimeException('A client stopped before the race started: '.collect($processes)
                    ->reject(fn (InvokedProcess $process): bool => $process->running())
                    ->map(fn (InvokedProcess $process): string => $process->errorOutput().$process->output())
                    ->implode(PHP_EOL));
            }

            Sleep::for(50)->milliseconds();
        }
    }

    private function waitingClientCount(): int
    {
        return DB::table('pg_locks')
            ->where('locktype', 'advisory')
            ->where('objid', self::StartingGateLock)
            ->where('granted', false)
            ->count();
    }

    /**
     * One client: waits at the gate, checks out once and prints the outcome.
     */
    private function checkOutAsClient(int $shopperId, int $storeId, ?string $couponCode): int
    {
        $this->fakeStripeForCheckout();
        $shopper = User::query()->findOrFail($shopperId);
        $store = Store::query()->findOrFail($storeId);
        $startCheckout = $this->laravel->make(StartCheckout::class);

        DB::select('SELECT pg_advisory_lock_shared(?)', [self::StartingGateLock]);

        try {
            $checkout = $startCheckout->handle($shopper, $store, $this->proofShippingAddress(), 'en', $couponCode);
            $this->line($checkout->isReused ? 'reused' : 'created');
        } catch (InsufficientStock) {
            $this->line('insufficient_stock');
        } catch (CouponRefused $refused) {
            $this->line("coupon_{$refused->reason->value}");
        }

        return self::SUCCESS;
    }
}
