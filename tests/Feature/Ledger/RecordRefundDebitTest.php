<?php

use App\Domain\Ledger\Actions\RecordRefundDebit;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Ledger\Queries\StoreBalance;
use App\Domain\Orders\Models\Order;

/*
 * The store gives back its share of a cancelled order (FR-034).
 */

/**
 * A paid order whose store was credited 12400 cents, held for 7 days.
 */
function creditedOrder(): Order
{
    $order = Order::factory()->paid()->create();
    app(RecordSaleCredit::class)->handle($order);

    return $order;
}

it('takes back exactly the credit, dated like it while it is held and now once it is free', function (int $daysLater, int $daysAfterPayment) {
    $this->freezeSecond();
    $paidAt = now();
    $order = creditedOrder();
    $this->travel($daysLater)->days();

    app(RecordRefundDebit::class)->handle($order);

    expect(VendorLedgerEntry::query()->where('type', LedgerEntryType::RefundDebit)->sole())
        ->amount_cents->toBe(-12400)
        ->store_id->toBe($order->store_id)
        ->order_id->toBe($order->id)
        ->available_at->toEqual($paidAt->copy()->addDays($daysAfterPayment));
})->with([
    'still held' => [2, 7],
    'already free' => [9, 9],
]);

it('adds nothing for an order that was never credited', function () {
    $order = Order::factory()->paid()->create();

    app(RecordRefundDebit::class)->handle($order);

    expect(VendorLedgerEntry::query()->count())->toBe(0);
});

it('takes the share back once', function () {
    $order = creditedOrder();

    app(RecordRefundDebit::class)->handle($order);
    app(RecordRefundDebit::class)->handle($order);

    expect(VendorLedgerEntry::query()->orderBy('id')->pluck('amount_cents')->all())->toBe([12400, -12400]);
});

it('takes back a share that was already paid out, leaving the balance below zero', function () {
    $order = creditedOrder();
    $this->travel(8)->days();
    $payout = VendorPayout::factory()->create(['store_id' => $order->store_id, 'amount_cents' => 12400]);
    VendorLedgerEntry::factory()->payoutDebit($payout)->create(['available_at' => now()]);

    app(RecordRefundDebit::class)->handle($order);

    expect(app(StoreBalance::class)->handle($order->store)->availableCents)->toBe(-12400);
});
