<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Actions\RecordRefundDebit;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Ledger\Queries\StoreBalance;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;

/*
 * `POST /api/admin/stores/{id}/payouts` (FR-010, US-STORE-07): records money paid to a store, never
 * more than is available and never twice by accident.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

/**
 * A sale of the store, credited as a payment credits it: 12400 cents, held for 7 days from the payment.
 */
function saleToPayOut(Store $store, int $paidDaysAgo = 8): Order
{
    $order = Order::factory()->for($store)->paid()->create(['paid_at' => now()->subDays($paidDaysAgo)]);
    app(RecordSaleCredit::class)->handle($order);

    return $order;
}

/**
 * @param  array<string, mixed>  $body
 */
function postPayout(Store $store, array $body, ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->postJson("/api/admin/stores/{$store->id}/payouts", $body);
}

/**
 * @return array{int, int} the store's available and pending cents
 */
function payoutBalanceOf(Store $store): array
{
    $balance = app(StoreBalance::class)->handle($store);

    return [$balance->availableCents, $balance->pendingCents];
}

/**
 * @return array{int, int} how many payouts and payout debits are written
 */
function payoutRowCounts(): array
{
    return [VendorPayout::query()->count(), VendorLedgerEntry::query()->where('type', LedgerEntryType::PayoutDebit)->count()];
}

describe('US-STORE-07 recording a payout', function () {
    it('records exactly the available balance, released this very second, with its debit', function () {
        $store = Store::factory()->active()->create();
        saleToPayOut($store, paidDaysAgo: 7);
        saleToPayOut($store, paidDaysAgo: 1);
        $admin = User::factory()->platformAdmin()->create(['name' => 'Karim Samir']);

        $response = postPayout($store, [
            'amount_cents' => 12400, 'paid_out_cents_seen' => 0, 'reference' => 'TRX-9', 'note' => 'December sales',
        ], $admin)
            ->assertCreated()
            ->assertJsonPath('data.amount_cents', 12400)
            ->assertJsonPath('data.reference', 'TRX-9')
            ->assertJsonPath('data.note', 'December sales')
            ->assertJsonPath('data.is_hidden', false)
            ->assertJsonPath('data.paid_at', now()->toIso8601String())
            ->assertJsonPath('data.store.id', $store->id)
            ->assertJsonPath('data.paid_by', 'Karim Samir');

        $payout = VendorPayout::query()->sole();
        expect($payout)
            ->id->toBe($response->json('data.id'))
            ->store_id->toBe($store->id)
            ->paid_by->toBe($admin->id);
        expect($payout->ledgerEntry)
            ->type->toBe(LedgerEntryType::PayoutDebit)
            ->store_id->toBe($store->id)
            ->amount_cents->toBe(-12400)
            ->available_at->toEqual(now());
        expect(payoutBalanceOf($store))->toBe([0, 12400]);
    });

    it('refuses more than the available balance with 422 and writes nothing', function (array $salesPaidDaysAgo, int $amount, int $available, int $pending) {
        $store = Store::factory()->active()->create();
        array_map(fn (int $daysAgo) => saleToPayOut($store, $daysAgo), $salesPaidDaysAgo);

        $response = postPayout($store, ['amount_cents' => $amount, 'paid_out_cents_seen' => 0])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'INSUFFICIENT_BALANCE');

        expect($response->json('details'))->toBe(['available_cents' => $available, 'pending_cents' => $pending, 'paid_out_cents' => 0]);
        expect(payoutRowCounts())->toBe([0, 0]);
    })->with([
        'one cent more than is available' => [[8, 1], 12401, 12400, 12400],
        'money that is still on hold' => [[1], 1, 0, 12400],
        'a store without any money' => [[], 1, 0, 0],
    ]);

    it('pays a suspended store', function () {
        $store = Store::factory()->suspended()->create();
        saleToPayOut($store);

        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 0])->assertCreated();
    });

    it('stores the reference and the note trimmed, and blank ones as null', function (?string $sent, ?string $stored) {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);

        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 0, 'reference' => $sent, 'note' => $sent])->assertCreated();

        expect(VendorPayout::query()->sole())->reference->toBe($stored)->note->toBe($stored);
    })->with([
        'surrounded by blanks' => ["  TRX-9\n", 'TRX-9'],
        'only blanks' => ['   ', null],
        'null' => [null, null],
    ]);

    it('lets the seller read the reference and the note', function () {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);
        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 0, 'reference' => 'TRX-9', 'note' => 'December sales'])
            ->assertCreated();

        $this->actingAs($store->owner)->getJson('/api/vendor/payouts')->assertOk()
            ->assertJsonPath('data.0.reference', 'TRX-9')
            ->assertJsonPath('data.0.note', 'December sales');
    });

    it('writes nothing when the payout debit cannot be written', function () {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);
        Exceptions::fake();
        VendorLedgerEntry::creating(fn () => throw new RuntimeException('The ledger write failed.'));

        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 0])->assertInternalServerError();

        Exceptions::assertReported(RuntimeException::class);
        expect(payoutRowCounts())->toBe([0, 0]);
    });
});

describe('US-STORE-07 AC1 a total paid out that is no longer the store\'s', function () {
    it('answers the same request sent twice with 409 and records one payout', function () {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);
        saleToPayOut($store);
        $body = ['amount_cents' => 12400, 'paid_out_cents_seen' => 0, 'reference' => 'TRX-1'];

        postPayout($store, $body)->assertCreated();
        $second = postPayout($store, $body)->assertConflict()->assertJsonPath('code', 'PAYOUTS_CHANGED');

        expect($second->json('details'))->toBe([
            'available_cents' => 12400,
            'pending_cents' => 0,
            'paid_out_cents' => 12400,
            'newest_payout' => ['amount_cents' => 12400, 'reference' => 'TRX-1', 'paid_at' => now()->toIso8601String()],
        ]);
        expect(payoutRowCounts())->toBe([1, 1]);
    });

    it('answers 409 rather than 422 when the amount is too high as well, naming the payout with the newest date', function () {
        $store = Store::factory()->active()->create();
        VendorPayout::factory()->for($store)->create(['amount_cents' => 300, 'paid_at' => now()->subDay()]);
        VendorPayout::factory()->for($store)->create(['amount_cents' => 200, 'paid_at' => now()->subDays(2)]);

        postPayout($store, ['amount_cents' => 1, 'paid_out_cents_seen' => 300])
            ->assertConflict()
            ->assertJsonPath('details.paid_out_cents', 500)
            ->assertJsonPath('details.newest_payout', ['amount_cents' => 300, 'reference' => null, 'paid_at' => now()->subDay()->toIso8601String()]);
    });

    it('answers 409 with no newest payout for a store that was never paid', function () {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);

        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 1])
            ->assertConflict()
            ->assertJsonPath('details.newest_payout', null);

        expect(payoutRowCounts())->toBe([0, 0]);
    });
});

describe('SC-013 the balance after payouts and refunds', function () {
    it('adds up after every step, also below zero, and never changes another store', function () {
        $store = Store::factory()->active()->create();
        $other = Store::factory()->active()->create();
        saleToPayOut($other);
        postPayout($other, ['amount_cents' => 400, 'paid_out_cents_seen' => 0])->assertCreated();
        $expectBalances = function (int $available, int $pending) use ($store, $other): void {
            expect(payoutBalanceOf($store))->toBe([$available, $pending]);
            expect(payoutBalanceOf($other))->toBe([12000, 0]);
        };

        $released = saleToPayOut($store);
        $held = saleToPayOut($store, paidDaysAgo: 1);
        $expectBalances(12400, 12400);

        postPayout($store, ['amount_cents' => 5000, 'paid_out_cents_seen' => 0])->assertCreated();
        $expectBalances(7400, 12400);

        app(RecordRefundDebit::class)->handle($held);
        $expectBalances(7400, 0);

        app(RecordRefundDebit::class)->handle($released);
        $expectBalances(-5000, 0);

        postPayout($store, ['amount_cents' => 1, 'paid_out_cents_seen' => 5000])
            ->assertUnprocessable()
            ->assertJsonPath('details', ['available_cents' => -5000, 'pending_cents' => 0, 'paid_out_cents' => 5000]);

        saleToPayOut($store);
        saleToPayOut($store);
        $expectBalances(19800, 0);

        postPayout($store, ['amount_cents' => 19800, 'paid_out_cents_seen' => 5000])->assertCreated();
        $expectBalances(0, 0);
    });
});

describe('payout validation', function () {
    it('rejects a value that breaks a rule with 422 and writes nothing', function (string $field, mixed $value) {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);

        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 0, $field => $value])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors($field);

        expect(payoutRowCounts())->toBe([0, 0]);
    })->with([
        'an amount of zero' => ['amount_cents', 0],
        'a negative amount' => ['amount_cents', -100],
        'an amount with a fraction' => ['amount_cents', 100.5],
        'an amount as a string' => ['amount_cents', '100'],
        'an amount as a boolean' => ['amount_cents', true],
        'an amount beyond bigint' => ['amount_cents', 1.0e19],
        'a negative total seen' => ['paid_out_cents_seen', -1],
        'a total seen as a string' => ['paid_out_cents_seen', '0'],
        'a total seen beyond bigint' => ['paid_out_cents_seen', 1.0e19],
        'a reference over 100 characters' => ['reference', str_repeat('a', 101)],
        'a note over 2000 characters' => ['note', str_repeat('a', 2001)],
    ]);

    it('requires the amount and the total seen', function () {
        postPayout(Store::factory()->active()->create(), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['amount_cents', 'paid_out_cents_seen']);
    });

    it('counts the longest reference and note in characters, once trimmed', function () {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);
        $reference = str_repeat('م', 100);
        $note = str_repeat('م', 2000);

        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 0, 'reference' => "  {$reference}  ", 'note' => "  {$note}  "])
            ->assertCreated();

        expect(VendorPayout::query()->sole())->reference->toBe($reference)->note->toBe($note);
    });
});

describe('payout access', function () {
    it('returns 401 to a guest', function () {
        $store = Store::factory()->active()->create();

        $this->postJson("/api/admin/stores/{$store->id}/payouts", ['amount_cents' => 100, 'paid_out_cents_seen' => 0])
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 and writes nothing for anyone but a platform admin who may change things', function (Closure $viewer, string $code) {
        $store = Store::factory()->active()->create();
        saleToPayOut($store);

        postPayout($store, ['amount_cents' => 100, 'paid_out_cents_seen' => 0], $viewer($store))
            ->assertForbidden()
            ->assertJsonPath('code', $code);

        expect(payoutRowCounts())->toBe([0, 0]);
    })->with([
        'the store\'s own seller' => [fn (Store $store): User => $store->owner, 'FORBIDDEN'],
        'the demo admin' => [fn (Store $store): User => User::factory()->platformAdmin()->demo(DemoRole::Admin)->create(), 'DEMO_READ_ONLY'],
    ]);

    it('returns 404 for a store that does not exist', function () {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)->postJson('/api/admin/stores/999999/payouts', ['amount_cents' => 100, 'paid_out_cents_seen' => 0])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});
