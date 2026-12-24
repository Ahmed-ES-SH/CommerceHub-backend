<?php

namespace App\Console\Commands\Concerns;

use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\StripeGateway;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * What the concurrency proofs share. They wipe their database, so they work only in
 * `{database}_concurrency`, never in production, and their checkouts meet a fake Stripe.
 */
trait UsesProofDatabase
{
    private function isRefusedInProduction(): bool
    {
        if (! $this->laravel->isProduction()) {
            return false;
        }

        $this->error('This command wipes its database and must not run in production.');

        return true;
    }

    /**
     * For the parent run: creates the proof database if it is missing, moves into it and empties it.
     */
    private function startWithEmptyProofDatabase(): void
    {
        $this->createProofDatabase();
        $this->useProofDatabase();
        $this->callSilently('migrate:fresh', ['--force' => true]);
    }

    /**
     * @throws RuntimeException when the connection does not end up in the proof database
     */
    private function useProofDatabase(): void
    {
        $connection = config('database.default');
        $name = $this->proofDatabaseName();
        config(["database.connections.{$connection}.database" => $name]);
        DB::purge($connection);

        // A connection URL would win over the database name set above.
        if (DB::scalar('SELECT current_database()') !== $name) {
            throw new RuntimeException("Refusing to run outside the database {$name}.");
        }
    }

    private function createProofDatabase(): void
    {
        $name = $this->proofDatabaseName();

        if (DB::table('pg_database')->where('datname', $name)->doesntExist()) {
            DB::statement('CREATE DATABASE '.DB::getQueryGrammar()->wrap($name));
        }
    }

    private function proofDatabaseName(): string
    {
        return config('database.connections.'.config('database.default').'.database').'_concurrency';
    }

    /**
     * Call before StartCheckout is resolved, because it takes the gateway then.
     */
    private function fakeStripeForCheckout(): void
    {
        config(['app.frontend_url' => 'https://shop.test', 'services.stripe.payment_method_configuration' => 'pmc_proof']);
        $this->laravel->instance(StripeGateway::class, new class extends StripeGateway
        {
            public function __construct() {}

            public function createCheckoutSession(CheckoutSessionRequest $request): array
            {
                return ['id' => "cs_proof_{$request->orderId}", 'url' => "https://checkout.stripe.test/{$request->orderId}"];
            }
        });
    }

    /**
     * @return array<string, string>
     */
    private function proofShippingAddress(): array
    {
        return ['recipient_name' => 'Concurrency Proof', 'line1' => '1 Test St', 'city' => 'Cairo', 'postal_code' => '11511', 'country' => 'EG'];
    }
}
