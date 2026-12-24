<?php

use App\Domain\Ledger\Actions\RecordRefundDebit;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * What `GET /api/vendor/balance` says the balance is made of, and what `GET /api/vendor/ledger` says
 * about each entry (contracts/vendor.md §Balance and payouts). "Now" is 2026-12-09 12:00 UTC.
 */

/**
 * A paid order whose store was credited as a payment does it: the total (subtotal + 2900) less the
 * fee of 500, so 12400 cents by default. Without a release time it was paid now and is held 7 days.
 */
function creditedSale(Store $store, ?string $releaseAt = null, int $subtotalCents = 10000): Order
{
    $order = Order::factory()->paid()->for($store)->create([
        'subtotal_cents' => $subtotalCents,
        'grand_total_cents' => $subtotalCents + 2900,
        'paid_at' => $releaseAt === null ? now() : Carbon::parse($releaseAt)->subDays(config('commerce.vendor_funds_hold_days')),
    ]);
    app(RecordSaleCredit::class)->handle($order);

    return $order;
}

/**
 * The entry that takes a credited order's share back, as a cancel writes it.
 */
function refundSale(Order $order): VendorLedgerEntry
{
    app(RecordRefundDebit::class)->handle($order);

    return VendorLedgerEntry::query()->where('order_id', $order->id)->where('type', LedgerEntryType::RefundDebit)->sole();
}

/**
 * A payout and the entry that takes it from the balance.
 *
 * @param  array<string, mixed>  $attributes
 */
function recordedPayout(Store $store, int $amountCents, array $attributes = []): VendorLedgerEntry
{
    $payout = VendorPayout::factory()->create(['store_id' => $store->id, 'amount_cents' => $amountCents, ...$attributes]);

    return VendorLedgerEntry::factory()->payoutDebit($payout)->create(['available_at' => now()]);
}

/**
 * Sets when the entry was written; the database's own clock gives every row of a test the same time.
 */
function writtenAt(VendorLedgerEntry $entry, string $createdAt): VendorLedgerEntry
{
    $entry->forceFill(['created_at' => $createdAt])->save();

    return $entry;
}

function readAsSeller(Store $store, string $path): TestResponse
{
    Sanctum::actingAs($store->owner);

    return test()->getJson('/api/vendor/'.$path);
}

beforeEach(function () {
    Carbon::setTestNow('2026-12-09 12:00:00');
});

describe('what the balance is made of', function () {
    it('adds up what customers paid, less the fee and the payouts, from the counted orders of its own store', function () {
        $store = Store::factory()->sellable()->create();
        $other = Store::factory()->sellable()->create();

        foreach ([$store, $other] as $seller) {
            creditedSale($seller, '2026-12-02 12:00:00');
            creditedSale($seller, subtotalCents: 20000);
            refundSale(creditedSale($seller));
            refundSale(creditedSale($seller, '2026-12-02 12:00:00'));
            recordedPayout($seller, 5000);
            recordedPayout($seller, 3000);
        }

        // Paid but never credited, as after a wrong amount.
        Order::factory()->paid()->for($store)->create();

        readAsSeller($store, 'balance')->assertOk()->assertJsonPath('data', [
            'available_cents' => 4400,
            'pending_cents' => 22400,
            'next_available_at' => '2026-12-16T12:00:00+00:00',
            'totals' => [
                'customers_paid_cents' => 35800,
                'orders_count' => 2,
                'platform_fee_cents' => 1000,
                'paid_out_cents' => 8000,
                'payouts_count' => 2,
                'balance_cents' => 26800,
            ],
            'release_days' => [['date' => '2026-12-16', 'amount_cents' => 22400]],
            'later_cents' => 0,
            'owed_refunds' => [],
        ]);
    });

    it('releases money on the next three UTC days that bring something and leaves the rest for later', function () {
        $store = Store::factory()->sellable()->create();
        refundSale(creditedSale($store, '2026-12-10 09:00:00'));
        creditedSale($store, '2026-12-11 00:00:00');
        creditedSale($store, '2026-12-11 23:59:59');
        creditedSale($store, '2026-12-12 00:00:00');
        creditedSale($store, '2026-12-14 12:00:00');
        creditedSale($store, '2026-12-15 12:00:00');
        creditedSale($store, '2026-12-16 12:00:00');

        readAsSeller($store, 'balance')->assertOk()
            ->assertJsonPath('data.pending_cents', 74400)
            ->assertJsonPath('data.next_available_at', '2026-12-10T09:00:00+00:00')
            ->assertJsonPath('data.release_days', [
                ['date' => '2026-12-11', 'amount_cents' => 24800],
                ['date' => '2026-12-12', 'amount_cents' => 12400],
                ['date' => '2026-12-14', 'amount_cents' => 12400],
            ])
            ->assertJsonPath('data.later_cents', 24800);
    });

    it('names the UTC day whatever time zone the database session is in', function () {
        $store = Store::factory()->sellable()->create();
        creditedSale($store, '2026-12-11 23:30:00');
        DB::statement("SET TIME ZONE 'Asia/Tokyo'");

        readAsSeller($store, 'balance')->assertOk()
            ->assertJsonPath('data.release_days', [['date' => '2026-12-11', 'amount_cents' => 12400]]);
    });

    it('lists the newest refunds taken from available money until they cover the debt', function (int $laterSaleSubtotalCents) {
        $store = Store::factory()->sellable()->create();
        $other = Store::factory()->sellable()->create();
        $orders = array_map(fn () => creditedSale($store, '2026-12-02 12:00:00'), range(1, 4));
        $otherOrder = creditedSale($other, '2026-12-02 12:00:00');
        recordedPayout($store, 49600);
        recordedPayout($other, 12400);

        // Taken back while still on hold, and the hold has ended since.
        Carbon::setTestNow('2026-12-03 12:00:00');
        writtenAt(refundSale(creditedSale($store, '2026-12-08 12:00:00')), '2026-12-08 12:00:00');
        Carbon::setTestNow('2026-12-09 12:00:00');

        $oldest = writtenAt(refundSale($orders[0]), '2026-12-05 12:00:00');
        $lowerId = writtenAt(refundSale($orders[1]), '2026-12-07 12:00:00');
        $between = writtenAt(refundSale($orders[2]), '2026-12-06 12:00:00');
        $higherId = writtenAt(refundSale($orders[3]), '2026-12-07 12:00:00');
        writtenAt(refundSale($otherOrder), '2026-12-08 12:00:00');
        creditedSale($store, '2026-12-08 12:00:00', $laterSaleSubtotalCents);

        $listed = fn (VendorLedgerEntry $refund, Order $order, string $day) => [
            'id' => $refund->id,
            'order_number' => $order->number,
            'amount_cents' => -12400,
            'created_at' => "2026-12-{$day}T12:00:00+00:00",
        ];

        readAsSeller($store, 'balance')->assertOk()->assertJsonPath('data.owed_refunds', [
            $listed($higherId, $orders[3], '07'),
            $listed($lowerId, $orders[1], '07'),
            $listed($between, $orders[2], '06'),
        ]);
    })->with([
        'three refunds cover it exactly' => 10000,
        'the third goes past it' => 20000,
    ]);
});

describe('the history', function () {
    it('lists the entries in the asked order, newest first between equal amounts', function (string $query, array $expected) {
        $store = Store::factory()->sellable()->create();
        $sale = fn (int $amountCents, string $day) => writtenAt(
            VendorLedgerEntry::factory()->saleCredit(Order::factory()->for($store)->create())->create(['amount_cents' => $amountCents]),
            "2026-12-{$day} 12:00:00",
        );
        $entries = [
            'first' => $sale(5000, '01'),
            'largest' => $sale(9000, '02'),
            'lower id' => $sale(5000, '03'),
            'higher id' => $sale(5000, '03'),
            'payout' => writtenAt(recordedPayout($store, 7000), '2026-12-04 12:00:00'),
        ];

        $response = readAsSeller($store, 'ledger'.$query)->assertOk();

        expect($response->json('data.*.id'))->toBe(array_map(fn (string $name) => $entries[$name]->id, $expected));
    })->with([
        'no sort' => ['', ['payout', 'higher id', 'lower id', 'largest', 'first']],
        'empty parameters' => ['?sort=&type=&page=&per_page=', ['payout', 'higher id', 'lower id', 'largest', 'first']],
        'oldest' => ['?sort=oldest', ['first', 'largest', 'lower id', 'higher id', 'payout']],
        'highest' => ['?sort=highest', ['largest', 'higher id', 'lower id', 'first', 'payout']],
        'lowest' => ['?sort=lowest', ['payout', 'higher id', 'lower id', 'first', 'largest']],
    ]);

    it('returns 422 for an unknown sort', function () {
        $store = Store::factory()->sellable()->create();

        readAsSeller($store, 'ledger?sort=newest')
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('sort');
    });

    it('counts every type in the whole history of its own store, whatever is listed', function () {
        $store = Store::factory()->sellable()->create();
        $other = Store::factory()->sellable()->create();
        refundSale(creditedSale($store));
        creditedSale($store);
        recordedPayout($store, 100);
        refundSale(creditedSale($other));
        recordedPayout($other, 100);

        readAsSeller($store, 'ledger?type=payout_debit&sort=oldest&per_page=1&page=2')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.counts', ['sale_credit' => 2, 'refund_debit' => 1, 'payout_debit' => 1]);
    });

    it('shows what a sale, a refund and a payout were made of', function () {
        $store = Store::factory()->sellable()->create();
        $order = creditedSale($store, '2026-12-02 12:00:00');
        $sale = writtenAt(VendorLedgerEntry::query()->where('order_id', $order->id)->sole(), '2026-11-25 12:00:00');
        $refund = writtenAt(refundSale($order), '2026-12-09 12:00:00');
        $payout = writtenAt(
            recordedPayout($store, 5000, ['reference' => 'TRF-1', 'note' => 'Weekly transfer']),
            '2026-12-09 12:00:00',
        );

        $rows = collect(readAsSeller($store, 'ledger')->assertOk()->json('data'))->keyBy('type');

        expect($rows['sale_credit'])->toBe([
            'id' => $sale->id, 'type' => 'sale_credit', 'amount_cents' => 12400,
            'order' => ['number' => $order->number], 'payout_id' => null,
            'available_at' => '2026-12-02T12:00:00+00:00', 'created_at' => '2026-11-25T12:00:00+00:00',
            'order_total_cents' => 12900, 'platform_fee_cents' => 500,
            'reference' => null, 'note' => null, 'on_hold' => false, 'taken_from' => null,
        ]);
        expect($rows['refund_debit'])->toBe([
            'id' => $refund->id, 'type' => 'refund_debit', 'amount_cents' => -12400,
            'order' => ['number' => $order->number], 'payout_id' => null,
            'available_at' => '2026-12-09T12:00:00+00:00', 'created_at' => '2026-12-09T12:00:00+00:00',
            'order_total_cents' => null, 'platform_fee_cents' => null,
            'reference' => null, 'note' => null, 'on_hold' => false, 'taken_from' => 'available',
        ]);
        expect($rows['payout_debit'])->toBe([
            'id' => $payout->id, 'type' => 'payout_debit', 'amount_cents' => -5000,
            'order' => null, 'payout_id' => $payout->payout_id,
            'available_at' => '2026-12-09T12:00:00+00:00', 'created_at' => '2026-12-09T12:00:00+00:00',
            'order_total_cents' => null, 'platform_fee_cents' => null,
            'reference' => 'TRF-1', 'note' => 'Weekly transfer', 'on_hold' => false, 'taken_from' => null,
        ]);
    });

    it('marks what is on hold, and keeps where a refund was taken from after the hold ends', function () {
        $store = Store::factory()->sellable()->create();
        $whileHeld = refundSale(creditedSale($store));
        $afterHold = refundSale(creditedSale($store, '2026-12-02 12:00:00'));
        $refunds = fn () => collect(readAsSeller($store, 'ledger?type=refund_debit')->json('data'))
            ->mapWithKeys(fn (array $row) => [$row['id'] => [$row['on_hold'], $row['taken_from']]])
            ->all();

        expect($refunds())->toEqual([$whileHeld->id => [true, 'pending'], $afterHold->id => [false, 'available']]);

        // The very moment the hold ends.
        Carbon::setTestNow('2026-12-16 12:00:00');

        expect($refunds())->toEqual([$whileHeld->id => [false, 'pending'], $afterHold->id => [false, 'available']]);
    });
});
