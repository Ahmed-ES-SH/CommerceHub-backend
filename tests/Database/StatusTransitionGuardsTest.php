<?php

use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/*
 * The database half of the state machines (spec §20.2). The application half lives in the enums
 * and tests/Unit/Orders/OrderTransitionsTest.php; both must agree with data-model.md.
 */

/**
 * Payment status each order status is stored with, chosen so that only the transition rule under
 * test can reject the row (orders_axes_consistency_check accepts every pairing below).
 *
 * @return array{payment_status: string, paid_at: ?CarbonInterface}
 */
function consistentPaymentAxis(string $status): array
{
    return match ($status) {
        'pending_payment', 'expired' => ['payment_status' => 'unpaid', 'paid_at' => null],
        'confirmed' => ['payment_status' => 'paid', 'paid_at' => now()],
        'cancelled' => ['payment_status' => 'refund_pending', 'paid_at' => now()],
    };
}

dataset('legal order status transitions', [
    ['pending_payment', 'confirmed'],
    ['pending_payment', 'expired'],
    ['pending_payment', 'cancelled'],
    ['confirmed', 'cancelled'],
]);

dataset('illegal order status transitions', [
    ['confirmed', 'pending_payment'],
    ['confirmed', 'expired'],
    ['expired', 'pending_payment'],
    ['expired', 'confirmed'],
    ['expired', 'cancelled'],
    ['cancelled', 'pending_payment'],
    ['cancelled', 'confirmed'],
    ['cancelled', 'expired'],
]);

dataset('legal store status transitions', [
    [null, 'pending'],
    ['pending', 'active'],
    ['pending', 'rejected'],
    ['rejected', 'pending'],
    ['active', 'suspended'],
    ['suspended', 'active'],
]);

/*
 * Not listed: a row with from_status NULL and a target other than `pending`. Its CHECK evaluates to
 * NULL, which PostgreSQL accepts, so schema v5 does not reject it (the same holds for NULL
 * from_value rows in order_status_history). ChangeStoreStatus never writes such a row; closing the
 * gap needs a schema v6 change.
 */
dataset('illegal store status transitions', [
    ['pending', 'suspended'],
    ['active', 'pending'],
    ['active', 'rejected'],
    ['rejected', 'active'],
    ['suspended', 'pending'],
]);

describe('spec §20.2 orders_status_transition_guard', function () {
    it('accepts a legal status change', function (string $from, string $to) {
        $order = Order::factory()->create(['status' => $from, ...consistentPaymentAxis($from)]);

        $error = databaseErrorOf(fn () => DB::table('orders')
            ->where('id', $order->id)
            ->update(['status' => $to, ...consistentPaymentAxis($to)]));

        expect($error)->toBeNull();
    })->with('legal order status transitions');

    it('rejects an illegal status change', function (string $from, string $to) {
        $order = Order::factory()->create(['status' => $from, ...consistentPaymentAxis($from)]);

        $error = databaseErrorOf(fn () => DB::table('orders')
            ->where('id', $order->id)
            ->update(['status' => $to, ...consistentPaymentAxis($to)]));

        expect($error?->getMessage())->toContain('illegal order status transition');
        expect($order->fresh()->status->value)->toBe($from);
    })->with('illegal order status transitions');
});

describe('spec §20.2 order_status_history_status_transition_check', function () {
    it('accepts a legal status-axis history row', function (?string $from, string $to) {
        $order = Order::factory()->create();

        $error = databaseErrorOf(fn () => DB::table('order_status_history')->insert([
            'order_id' => $order->id,
            'axis' => 'status',
            'from_value' => $from,
            'to_value' => $to,
            'actor_type' => 'system',
        ]));

        expect($error)->toBeNull();
    })->with([
        [null, 'pending_payment'],
        ['pending_payment', 'confirmed'],
        ['pending_payment', 'expired'],
        ['pending_payment', 'cancelled'],
        ['confirmed', 'cancelled'],
    ]);

    it('rejects an illegal status-axis history row', function (?string $from, string $to) {
        $order = Order::factory()->create();

        $error = databaseErrorOf(fn () => DB::table('order_status_history')->insert([
            'order_id' => $order->id,
            'axis' => 'status',
            'from_value' => $from,
            'to_value' => $to,
            'actor_type' => 'system',
        ]));

        expect($error?->getMessage())->toContain('order_status_history_status_transition_check');
    })->with('illegal order status transitions');
});

describe('spec §20.2 store_status_history_transition_check', function () {
    it('accepts a legal store history row', function (?string $from, string $to) {
        $store = Store::factory()->create();

        $error = databaseErrorOf(fn () => DB::table('store_status_history')->insert([
            'store_id' => $store->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => 'admin',
        ]));

        expect($error)->toBeNull();
    })->with('legal store status transitions');

    it('rejects an illegal store history row', function (?string $from, string $to) {
        $store = Store::factory()->create();

        $error = databaseErrorOf(fn () => DB::table('store_status_history')->insert([
            'store_id' => $store->id,
            'from_status' => $from,
            'to_status' => $to,
            'actor_type' => 'admin',
        ]));

        expect($error?->getMessage())->toContain('store_status_history_transition_check');
    })->with('illegal store status transitions');
});
