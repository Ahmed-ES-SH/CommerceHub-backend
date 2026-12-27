<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/admin/store-balances` (FR-010): what every store is owed and has been paid.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

function readStoreBalances(?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson('/api/admin/store-balances');
}

/**
 * The ledger credit of one sale, released now unless a time is given.
 */
function storeLedgerSale(Store $store, int $amountCents, ?Carbon $availableAt = null): Order
{
    $order = Order::factory()->for($store)->create();
    VendorLedgerEntry::factory()->saleCredit($order)->create(['amount_cents' => $amountCents, 'available_at' => $availableAt ?? now()]);

    return $order;
}

/**
 * A payout and the debit it writes in the ledger.
 */
function storeLedgerPayout(Store $store, int $amountCents, ?Carbon $paidAt = null): VendorPayout
{
    $payout = VendorPayout::factory()->for($store)->create(['amount_cents' => $amountCents, 'paid_at' => $paidAt ?? now()]);
    VendorLedgerEntry::factory()->payoutDebit($payout)->create(['available_at' => $payout->paid_at]);

    return $payout;
}

describe('FR-010 a row of the store balances', function () {
    it('sums several entries and several payouts of a suspended store without multiplying them', function () {
        config(['commerce.image.disk' => 'public', 'filesystems.disks.public.url' => 'https://img.test']);
        $store = Store::factory()->suspended()->for(User::factory()->create(['name' => 'Omar Khaled']), 'owner')->create([
            'slug' => 'cedar', 'name' => 'Cedar Home', 'theme' => ['primary_color' => '#112233'], 'logo_object_key' => 'stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70',
        ]);
        storeLedgerSale($store, 10000, now()->subDay());
        storeLedgerSale($store, 7000);
        storeLedgerSale($store, 500, now()->addSecond());
        storeLedgerSale($store, 300, now()->addDays(3));
        storeLedgerPayout($store, 2000, now()->subDays(2));
        storeLedgerPayout($store, 1000, now()->subHour());

        $response = readStoreBalances()->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('links');

        expect($response->json('data.0'))->toBe([
            'store' => [
                'id' => $store->id,
                'slug' => 'cedar',
                'name' => 'Cedar Home',
                'theme' => ['primary_color' => '#112233'],
                'logo' => ['urls' => [
                    '128' => 'https://img.test/stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70_128.webp',
                    '512' => 'https://img.test/stores/1/0b6f2a52-7c1e-4d4b-9a3e-2f8d5c9e1a70_512.webp',
                ]],
                'initials' => 'CH',
                'status' => 'suspended',
            ],
            'owner_name' => 'Omar Khaled',
            'available_cents' => 14000,
            'pending_cents' => 800,
            'paid_out_cents' => 3000,
            'last_payout_at' => now()->subHour()->toIso8601String(),
        ]);
    });
});

describe('FR-010 the list and its totals', function () {
    it('orders by available, name and id, and counts only money above zero as ready to pay out', function () {
        $zeta = Store::factory()->active()->create(['name' => 'Zeta']);
        $firstTwin = Store::factory()->active()->create(['name' => 'Amber']);
        $secondTwin = Store::factory()->active()->create(['name' => 'Amber']);
        $rich = Store::factory()->active()->create(['name' => 'Rich']);
        $paidUp = Store::factory()->active()->create(['name' => 'Paid up']);
        $inDebt = Store::factory()->active()->create(['name' => 'Aardvark']);
        storeLedgerSale($zeta, 4000);
        storeLedgerSale($secondTwin, 4000);
        storeLedgerSale($firstTwin, 4000);
        storeLedgerSale($rich, 9000);
        storeLedgerSale($paidUp, 1500);
        storeLedgerPayout($paidUp, 1500);
        $refunded = storeLedgerSale($inDebt, 2500);
        storeLedgerPayout($inDebt, 2500);
        VendorLedgerEntry::factory()->refundDebit($refunded)->create(['amount_cents' => -2500, 'available_at' => now()]);
        storeLedgerSale($inDebt, 100, now()->addDay());

        $response = readStoreBalances()->assertOk();

        expect($response->json('data.*.store.id'))
            ->toBe([$rich->id, $firstTwin->id, $secondTwin->id, $zeta->id, $paidUp->id, $inDebt->id]);
        expect($response->json('data.4.available_cents'))->toBe(0);
        expect($response->json('data.5.available_cents'))->toBe(-2500);
        expect($response->json('data.0.last_payout_at'))->toBeNull();
        expect($response->json('data.0.paid_out_cents'))->toBe(0);
        expect($response->json('meta.totals'))->toBe([
            'ready_to_pay_out_cents' => 21000,
            'payable_store_count' => 4,
            'pending_cents' => 100,
            'paid_out_cents' => 4000,
        ]);
    });

    it('answers an empty list with zero totals when no store has a ledger entry', function () {
        Store::factory()->active()->create();

        $response = readStoreBalances()->assertOk();

        expect($response->json())->toBe([
            'data' => [],
            'meta' => ['totals' => [
                'ready_to_pay_out_cents' => 0,
                'payable_store_count' => 0,
                'pending_cents' => 0,
                'paid_out_cents' => 0,
            ]],
        ]);
    });

    it('runs the same number of queries for one store as for three', function () {
        $admin = User::factory()->platformAdmin()->create();
        $addStore = function (): void {
            $store = Store::factory()->active()->create();
            storeLedgerSale($store, 1000);
            storeLedgerPayout($store, 100);
        };
        $queriesToRead = function () use ($admin): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            readStoreBalances($admin)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $addStore();
        $forOne = $queriesToRead();

        $addStore();
        $addStore();

        expect($queriesToRead())->toBe($forOne);
    });
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads the store balances', function () {
    it('hides the name of a real owner and shows a seeded one', function () {
        $real = Store::factory()->active()->for(User::factory()->create(['name' => 'Omar Khaled']), 'owner')->create();
        $seeded = Store::factory()->active()->for(User::factory()->demo()->create(['name' => 'Salma Nabil']), 'owner')->create();
        storeLedgerSale($real, 2000);
        storeLedgerSale($seeded, 1000);

        $response = readStoreBalances(User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())->assertOk();

        expect($response->json('data.*.owner_name'))->toBe(['O••• K•••', 'Salma Nabil']);
    });
});

describe('store balances access', function () {
    it('returns 401 to a guest', function () {
        $this->getJson('/api/admin/store-balances')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to a seller', function () {
        $seller = Store::factory()->active()->create()->owner;

        readStoreBalances($seller)->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    });
});
