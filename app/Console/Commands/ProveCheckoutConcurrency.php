<?php

namespace App\Console\Commands;

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Checkout\Actions\StartCheckout;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Exceptions\InsufficientStock;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Models\Store;
use Illuminate\Console\Command;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use RuntimeException;

/**
 * Proves with real parallel processes that checkout never oversells (SC-002) and that one shopper
 * gets one pending order per store (SC-003); a test inside a transaction cannot show either
 * (research R4). Stripe is faked.
 *
 * It works in its own database, `{database}_concurrency`, which it creates and wipes on every run,
 * so the development and test databases are never touched. The same command runs again as each
 * client (`--shopper`, `--store`, set only by the parent run). Clients wait on a PostgreSQL
 * advisory lock and are let go together.
 */
class ProveCheckoutConcurrency extends Command
{
    private const int StartingGateLock = 4_202_002;

    private const int ClientTimeoutSeconds = 120;

    protected $signature = 'checkout:prove-concurrency
        {--clients=20 : Parallel checkout processes}
        {--stock=5 : Units in stock; each client buys one}
        {--same-user : Every client is the same shopper}
        {--shopper= : Internal: run as one client for this user id}
        {--store= : Internal: the store the client checks out}';

    protected $description = 'Prove that parallel checkouts never oversell and never create two pending orders';

    public function handle(): int
    {
        if ($this->laravel->isProduction()) {
            $this->error('This command wipes its database and must not run in production.');

            return self::FAILURE;
        }

        if ($this->option('shopper') !== null) {
            $this->useProofDatabase();

            return $this->checkOutAsClient((int) $this->option('shopper'), (int) $this->option('store'));
        }

        $this->createProofDatabase();
        $this->useProofDatabase();
        $this->callSilently('migrate:fresh', ['--force' => true]);

        return $this->prove((int) $this->option('clients'), (int) $this->option('stock'), (bool) $this->option('same-user'));
    }

    private function prove(int $clients, int $stock, bool $isSameUser): int
    {
        $variant = ProductVariant::factory()
            ->for(Product::factory()->for(Store::factory()->sellable())->active())
            ->withStock($stock)
            ->create();
        $results = $this->runClients($variant, $this->shopperIds($variant, $clients, $isSameUser));

        $variant->refresh();
        $pendingOrders = Order::query()->where('status', OrderStatus::PendingPayment)->count();
        $expected = $isSameUser
            ? ['created' => 1, 'reused' => $clients - 1]
            : ['created' => min($stock, $clients), 'insufficient_stock' => max(0, $clients - $stock)];

        $this->table(['Clients', 'On hand', 'Reserved', 'Pending orders', 'Client results'], [[
            $clients, $variant->on_hand, $variant->reserved, $pendingOrders, $results->toJson(),
        ]]);

        $isProven = $results->sortKeys()->all() === collect($expected)->filter()->sortKeys()->all()
            && $pendingOrders === $expected['created']
            && $variant->reserved === $expected['created']
            && $variant->reserved <= $variant->on_hand;

        if (! $isProven) {
            $this->error('Not proven. Expected client results: '.json_encode(array_filter($expected)));

            return self::FAILURE;
        }

        $this->info("Proven: {$pendingOrders} pending order(s) for {$stock} unit(s) and {$clients} parallel clients.");

        return self::SUCCESS;
    }

    /**
     * @return list<int> the shopper of each client, every one with one unit in the cart
     */
    private function shopperIds(ProductVariant $variant, int $clients, bool $isSameUser): array
    {
        $shoppers = User::factory()->count($isSameUser ? 1 : $clients)->create();

        foreach ($shoppers as $shopper) {
            CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id]);
        }

        return $isSameUser ? array_fill(0, $clients, $shoppers->sole()->id) : $shoppers->modelKeys();
    }

    /**
     * @param  list<int>  $shopperIds
     * @return Collection<string, int> outcome => number of clients
     */
    private function runClients(ProductVariant $variant, array $shopperIds): Collection
    {
        DB::select('SELECT pg_advisory_lock(?)', [self::StartingGateLock]);

        $processes = array_map(
            fn (int $shopperId): InvokedProcess => Process::timeout(self::ClientTimeoutSeconds)->start([
                PHP_BINARY, base_path('artisan'), 'checkout:prove-concurrency', "--shopper={$shopperId}", "--store={$variant->store_id}",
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
    private function checkOutAsClient(int $shopperId, int $storeId): int
    {
        $this->fakeStripe();
        config(['app.frontend_url' => 'https://shop.test', 'services.stripe.payment_method_configuration' => 'pmc_proof']);
        $shopper = User::query()->findOrFail($shopperId);
        $store = Store::query()->findOrFail($storeId);
        $startCheckout = $this->laravel->make(StartCheckout::class);

        DB::select('SELECT pg_advisory_lock_shared(?)', [self::StartingGateLock]);

        try {
            $checkout = $startCheckout->handle($shopper, $store, [
                'recipient_name' => 'Concurrency Proof', 'line1' => '1 Test St', 'city' => 'Cairo', 'postal_code' => '11511', 'country' => 'EG',
            ], locale: 'en');
            $this->line($checkout->isReused ? 'reused' : 'created');
        } catch (InsufficientStock) {
            $this->line('insufficient_stock');
        }

        return self::SUCCESS;
    }

    private function fakeStripe(): void
    {
        $this->laravel->instance(StripeGateway::class, new class extends StripeGateway
        {
            public function __construct() {}

            public function createCheckoutSession(CheckoutSessionRequest $request): array
            {
                return ['id' => "cs_proof_{$request->orderId}", 'url' => "https://checkout.stripe.test/{$request->orderId}"];
            }
        });
    }

    private function createProofDatabase(): void
    {
        $name = $this->proofDatabaseName();

        if (DB::table('pg_database')->where('datname', $name)->doesntExist()) {
            DB::statement('CREATE DATABASE '.DB::getQueryGrammar()->wrap($name));
        }
    }

    private function useProofDatabase(): void
    {
        $connection = config('database.default');
        config(["database.connections.{$connection}.database" => $this->proofDatabaseName()]);
        DB::purge($connection);
    }

    private function proofDatabaseName(): string
    {
        return config('database.connections.'.config('database.default').'.database').'_concurrency';
    }
}
