<?php

use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Creates a ledger entry for a store with an explicit creation time, so the newest-first
 * order of the ledger does not depend on the database clock.
 *
 * @param  array<string, mixed>  $attributes
 */
function createVendorLedgerEntry(Store $store, array $attributes, ?Carbon $createdAt = null): VendorLedgerEntry
{
    $entry = VendorLedgerEntry::factory()->create([
        'store_id' => $store->id,
        ...$attributes,
    ]);

    if ($createdAt !== null) {
        $entry->forceFill(['created_at' => $createdAt])->save();
    }

    return $entry;
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('US2 AC5 FR-010 vendor balance', function () {
    it('reports an empty balance for a store without ledger entries', function () {
        $store = Store::factory()->active()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/balance')->assertOk()
            ->assertJsonPath('data', [
                'available_cents' => 0,
                'pending_cents' => 0,
                'next_available_at' => null,
                'totals' => [
                    'customers_paid_cents' => 0,
                    'orders_count' => 0,
                    'platform_fee_cents' => 0,
                    'paid_out_cents' => 0,
                    'payouts_count' => 0,
                    'balance_cents' => 0,
                ],
                'release_days' => [],
                'later_cents' => 0,
                'owed_refunds' => [],
            ]);
    });

    it('splits the entries into available and pending and reports the next release', function () {
        $store = Store::factory()->active()->create();
        $releasedOrder = Order::factory()->create(['store_id' => $store->id]);
        $pendingOrder = Order::factory()->create(['store_id' => $store->id]);
        $payout = VendorPayout::factory()->create(['store_id' => $store->id, 'amount_cents' => 2000, 'paid_at' => now()]);

        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 10000,
            'order_id' => $releasedOrder->id,
            'available_at' => now()->subDay(),
        ]);
        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 5000,
            'order_id' => $pendingOrder->id,
            'available_at' => now()->addDays(3),
        ]);
        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::PayoutDebit,
            'amount_cents' => -2000,
            'order_id' => null,
            'payout_id' => $payout->id,
            'available_at' => now(),
        ]);

        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/balance')->assertOk();

        expect($response->json('data.available_cents'))->toBe(8000);
        expect($response->json('data.pending_cents'))->toBe(5000);
        expect($response->json('data.next_available_at'))->toBe(now()->addDays(3)->toIso8601String());
    });

    it('counts an entry released exactly now as available', function () {
        $store = Store::factory()->active()->create();
        $order = Order::factory()->create(['store_id' => $store->id]);

        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 7000,
            'order_id' => $order->id,
            'available_at' => now(),
        ]);

        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/balance')->assertOk();

        expect($response->json('data.available_cents'))->toBe(7000);
        expect($response->json('data.pending_cents'))->toBe(0);
        expect($response->json('data.next_available_at'))->toBeNull();
        expect($response->json('data.release_days'))->toBe([]);
    });

    it('nets a refund debit of a pending credit out of the pending balance', function () {
        $store = Store::factory()->active()->create();
        $order = Order::factory()->create(['store_id' => $store->id]);
        $availableAt = now()->addDays(3);

        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 10000,
            'order_id' => $order->id,
            'available_at' => $availableAt,
        ]);
        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::RefundDebit,
            'amount_cents' => -10000,
            'order_id' => $order->id,
            'available_at' => $availableAt,
        ]);

        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/balance')->assertOk();

        expect($response->json('data.available_cents'))->toBe(0);
        expect($response->json('data.pending_cents'))->toBe(0);
        expect($response->json('data.next_available_at'))->toBe($availableAt->toIso8601String());
    });

    it('computes the balance with the application clock, not the database clock', function () {
        $store = Store::factory()->active()->create();
        $order = Order::factory()->create(['store_id' => $store->id]);

        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 9000,
            'order_id' => $order->id,
            'available_at' => now()->addMinute(),
        ]);

        $vendor = User::findOrFail($store->owner_id);

        $this->actingAs($vendor)->getJson('/api/vendor/balance')->assertOk()
            ->assertJsonPath('data.available_cents', 0)
            ->assertJsonPath('data.pending_cents', 9000);

        $this->travelTo(now()->addMinutes(2));

        $this->actingAs($vendor)->getJson('/api/vendor/balance')->assertOk()
            ->assertJsonPath('data.available_cents', 9000)
            ->assertJsonPath('data.pending_cents', 0);
    });

    it('lists the ledger newest first with the contract keys', function () {
        $store = Store::factory()->active()->create();
        $order = Order::factory()->create(['store_id' => $store->id]);
        $payout = VendorPayout::factory()->create(['store_id' => $store->id, 'amount_cents' => 3000, 'paid_at' => now()]);

        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 10000,
            'order_id' => $order->id,
            'available_at' => now()->subDay(),
        ], now()->subHours(2));
        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::PayoutDebit,
            'amount_cents' => -3000,
            'order_id' => null,
            'payout_id' => $payout->id,
            'available_at' => now(),
        ], now()->subHour());

        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/ledger')->assertOk();

        expect($response->json('data'))->toHaveCount(2);
        expect(array_keys($response->json('data.0')))->toBe([
            'id', 'type', 'amount_cents', 'order', 'payout_id', 'available_at', 'created_at',
            'order_total_cents', 'platform_fee_cents', 'reference', 'note', 'on_hold', 'taken_from',
        ]);
        expect($response->json('data.0.type'))->toBe('payout_debit');
        expect($response->json('data.0.amount_cents'))->toBe(-3000);
        expect($response->json('data.0.order'))->toBeNull();
        expect($response->json('data.0.payout_id'))->toBe($payout->id);
        expect($response->json('data.0.available_at'))->toBe(now()->toIso8601String());
        expect($response->json('data.0.created_at'))->toBe(now()->subHour()->toIso8601String());

        expect($response->json('data.1.type'))->toBe('sale_credit');
        expect($response->json('data.1.amount_cents'))->toBe(10000);
        expect($response->json('data.1.order.number'))->toBe($order->number);
        expect($response->json('data.1.payout_id'))->toBeNull();
        expect($response->json('data.1.available_at'))->toBe(now()->subDay()->toIso8601String());
    });

    it('filters the ledger by entry type', function () {
        $store = Store::factory()->active()->create();
        $order = Order::factory()->create(['store_id' => $store->id]);
        $payout = VendorPayout::factory()->create(['store_id' => $store->id, 'amount_cents' => 3000, 'paid_at' => now()]);

        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 10000,
            'order_id' => $order->id,
            'available_at' => now()->subDay(),
        ]);
        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::PayoutDebit,
            'amount_cents' => -3000,
            'order_id' => null,
            'payout_id' => $payout->id,
            'available_at' => now(),
        ]);

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson('/api/vendor/ledger?type=sale_credit')
            ->assertOk();

        expect($response->json('data'))->toHaveCount(1);
        expect($response->json('data.0.type'))->toBe('sale_credit');
        expect($response->json('meta.total'))->toBe(1);
    });

    it('rejects an unknown ledger entry type', function () {
        $store = Store::factory()->active()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/ledger?type=bogus')->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('type');
    });

    it('paginates the ledger with the contract defaults', function () {
        $store = Store::factory()->active()->create();

        foreach (range(1, 21) as $ignored) {
            $order = Order::factory()->create(['store_id' => $store->id]);

            createVendorLedgerEntry($store, [
                'type' => LedgerEntryType::SaleCredit,
                'amount_cents' => 1000,
                'order_id' => $order->id,
                'available_at' => now(),
            ]);
        }

        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/ledger')->assertOk();

        expect($response->json('meta.per_page'))->toBe(20);
        expect($response->json('meta.total'))->toBe(21);
        expect($response->json('data'))->toHaveCount(20);
    });

    it('rejects a page size above the contract maximum', function () {
        $store = Store::factory()->active()->create();

        $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/ledger?per_page=101')->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('per_page');
    });

    it('lists the payouts newest first with the contract keys', function () {
        $store = Store::factory()->active()->create();

        VendorPayout::factory()->create([
            'store_id' => $store->id,
            'amount_cents' => 5000,
            'reference' => 'TRF-OLD',
            'note' => 'First transfer',
            'paid_at' => now()->subDays(2),
        ]);
        VendorPayout::factory()->create([
            'store_id' => $store->id,
            'amount_cents' => 7500,
            'reference' => 'TRF-NEW',
            'note' => 'Second transfer',
            'paid_at' => now(),
        ]);

        $response = $this->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/payouts')->assertOk();

        expect($response->json('data'))->toHaveCount(2);
        expect(array_keys($response->json('data.0')))->toBe(['id', 'amount_cents', 'reference', 'note', 'paid_at']);
        expect($response->json('data.0.amount_cents'))->toBe(7500);
        expect($response->json('data.0.reference'))->toBe('TRF-NEW');
        expect($response->json('data.0.note'))->toBe('Second transfer');
        expect($response->json('data.0.paid_at'))->toBe(now()->toIso8601String());
        expect($response->json('data.1.reference'))->toBe('TRF-OLD');
    });

    it('never exposes the ledger or the payouts of another store', function () {
        $store = Store::factory()->active()->create();
        $otherStore = Store::factory()->active()->create();
        $otherOrder = Order::factory()->create(['store_id' => $otherStore->id]);

        createVendorLedgerEntry($otherStore, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 50000,
            'order_id' => $otherOrder->id,
            'available_at' => now()->subDay(),
        ]);
        VendorPayout::factory()->create(['store_id' => $otherStore->id, 'amount_cents' => 50000, 'paid_at' => now()]);

        $vendor = User::findOrFail($store->owner_id);

        $this->actingAs($vendor)->getJson('/api/vendor/ledger')->assertOk()->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.counts', ['sale_credit' => 0, 'refund_debit' => 0, 'payout_debit' => 0]);
        $this->actingAs($vendor)->getJson('/api/vendor/payouts')->assertOk()->assertJsonCount(0, 'data');

        $balance = $this->actingAs($vendor)->getJson('/api/vendor/balance')->assertOk();

        expect($balance->json('data.available_cents'))->toBe(0);
        expect($balance->json('data.pending_cents'))->toBe(0);
    });

    it('lets a suspended store read its balance, ledger and payouts', function () {
        $store = Store::factory()->suspended()->create();
        $order = Order::factory()->create(['store_id' => $store->id]);

        createVendorLedgerEntry($store, [
            'type' => LedgerEntryType::SaleCredit,
            'amount_cents' => 4200,
            'order_id' => $order->id,
            'available_at' => now()->subDay(),
        ]);
        VendorPayout::factory()->create(['store_id' => $store->id, 'amount_cents' => 1000, 'paid_at' => now()]);

        $vendor = User::findOrFail($store->owner_id);

        $this->actingAs($vendor)->getJson('/api/vendor/balance')->assertOk()
            ->assertJsonPath('data.available_cents', 4200);
        $this->actingAs($vendor)->getJson('/api/vendor/ledger')->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($vendor)->getJson('/api/vendor/payouts')->assertOk()->assertJsonCount(1, 'data');
    });

    it('forbids a user without a store', function () {
        $user = User::factory()->create();

        $this->actingAs($user)->getJson('/api/vendor/balance')->assertForbidden();
        $this->actingAs($user)->getJson('/api/vendor/ledger')->assertForbidden();
        $this->actingAs($user)->getJson('/api/vendor/payouts')->assertForbidden();
    });

    it('serves the ledger page with the same number of queries for one entry of each type and for three', function () {
        $queriesFor = function (int $perType): int {
            $store = Store::factory()->active()->create();

            foreach (range(1, $perType) as $ignored) {
                $order = Order::factory()->create(['store_id' => $store->id]);
                VendorLedgerEntry::factory()->saleCredit($order)->create();
                VendorLedgerEntry::factory()->refundDebit($order)->create();
                VendorLedgerEntry::factory()->payoutDebit(VendorPayout::factory()->create(['store_id' => $store->id]))->create();
            }

            $vendor = User::findOrFail($store->owner_id);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($vendor)->getJson('/api/vendor/ledger')->assertOk()->assertJsonCount(3 * $perType, 'data');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        expect($queriesFor(3))->toBe($queriesFor(1));
    });
});
