<?php

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/*
 * Replays ../docs/verify-late-payment-refund.sql at database level (US5 AC3, AC5). The expected
 * result of that script on schema v5 is: step 3 rejected, steps 4–6 succeed, steps 7–9 rejected.
 * The webhook path that drives these rows is covered in tests/Feature/Payments/LatePaymentTest.php.
 */

/**
 * Creates a pending order for the customer that uses the coupon, as pg_temp.new_order() does.
 */
function pendingOrderWithCoupon(User $customer, Coupon $coupon): Order
{
    return Order::factory()->for($customer)->for($coupon->store)->create([
        'subtotal_cents' => 10000,
        'discount_cents' => 1000,
        'shipping_cents' => 500,
        'tax_cents' => 0,
        'grand_total_cents' => 9500,
        'platform_fee_cents' => 450,
        'tax_rate_bps' => 0,
        'coupon_id' => $coupon->id,
        'coupon_code' => $coupon->code,
    ]);
}

function updateOrder(Order $order, array $columns): void
{
    DB::table('orders')->where('id', $order->id)->update($columns);
}

it('refunds a late payment on the payment axis while the order stays expired (US5 AC3, AC5)', function () {
    $customer = User::factory()->create();
    $coupon = Coupon::factory()->percentage(1000)->create(['code' => 'SAVE10', 'usage_limit' => 100]);

    // 1. The first order uses SAVE10 and expires unpaid, which frees the coupon slot.
    $lateOrder = pendingOrderWithCoupon($customer, $coupon);
    updateOrder($lateOrder, ['status' => 'expired', 'expired_at' => now()]);

    // 2. The customer reuses SAVE10 on a second order and pays it.
    $paidOrder = pendingOrderWithCoupon($customer, $coupon);
    updateOrder($paidOrder, ['status' => 'confirmed', 'payment_status' => 'paid', 'paid_at' => now()]);

    // 3. The old v4 path (expired -> cancelled) is rejected.
    expect(databaseErrorOf(fn () => updateOrder($lateOrder, [
        'status' => 'cancelled', 'payment_status' => 'refund_pending', 'paid_at' => now(),
        'cancelled_at' => now(), 'refund_requested_at' => now(),
    ])))->not->toBeNull();

    // 4. The v5 path: status stays expired and the refund runs on the payment axis.
    expect(databaseErrorOf(function () use ($lateOrder) {
        updateOrder($lateOrder, ['payment_status' => 'refund_pending', 'paid_at' => now(), 'refund_requested_at' => now()]);
        DB::table('order_status_history')->insert([
            ['order_id' => $lateOrder->id, 'axis' => 'payment_status', 'from_value' => 'unpaid', 'to_value' => 'paid', 'actor_type' => 'stripe', 'reason' => null],
            ['order_id' => $lateOrder->id, 'axis' => 'payment_status', 'from_value' => 'paid', 'to_value' => 'refund_pending', 'actor_type' => 'system', 'reason' => 'ORDER_NOT_PAYABLE'],
        ]);
        updateOrder($lateOrder, ['payment_status' => 'refunded', 'refunded_at' => now()]);
    }))->toBeNull();

    // 5. AMOUNT_MISMATCH on a pending order without a coupon: pending_payment -> cancelled.
    $mismatchedOrder = Order::factory()->for($customer)->for($coupon->store)->create();
    expect(databaseErrorOf(fn () => updateOrder($mismatchedOrder, [
        'status' => 'cancelled', 'payment_status' => 'refund_pending', 'paid_at' => now(),
        'cancelled_at' => now(), 'refund_requested_at' => now(),
    ])))->toBeNull();

    // 6. A normal cancellation of a confirmed order still works.
    expect(databaseErrorOf(fn () => updateOrder($paidOrder, [
        'status' => 'cancelled', 'payment_status' => 'refund_pending', 'cancelled_at' => now(), 'refund_requested_at' => now(),
    ])))->toBeNull();

    // 7. A paid cancellation keeps the coupon slot: reusing SAVE10 again fails on the unique index.
    expect(databaseErrorOf(fn () => pendingOrderWithCoupon($customer, $coupon))?->getMessage())
        ->toContain('orders_coupon_once_per_customer');

    // 8. Terminal states cannot be confirmed again.
    expect(databaseErrorOf(fn () => updateOrder($paidOrder, ['status' => 'confirmed', 'payment_status' => 'paid'])))->not->toBeNull();
    expect(databaseErrorOf(fn () => updateOrder($lateOrder, ['status' => 'confirmed', 'payment_status' => 'paid'])))->not->toBeNull();

    // 9. A status-axis history row for expired -> cancelled is rejected.
    expect(databaseErrorOf(fn () => DB::table('order_status_history')->insert([
        'order_id' => $lateOrder->id, 'axis' => 'status', 'from_value' => 'expired', 'to_value' => 'cancelled',
        'actor_type' => 'system', 'reason' => 'ORDER_NOT_PAYABLE',
    ])))->not->toBeNull();

    $finalStates = Order::query()
        ->whereKey([$lateOrder->id, $paidOrder->id, $mismatchedOrder->id])
        ->get()
        ->mapWithKeys(fn (Order $order) => [$order->id => [$order->status->value, $order->payment_status->value]]);

    expect($finalStates->all())->toEqual([
        $lateOrder->id => ['expired', 'refunded'],
        $paidOrder->id => ['cancelled', 'refund_pending'],
        $mismatchedOrder->id => ['cancelled', 'refund_pending'],
    ]);
});
