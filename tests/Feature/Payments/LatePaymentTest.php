<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\RefundOrder;
use Illuminate\Support\Facades\Queue;

/*
 * A payment that arrives after its order expired (US-CHK-05): the order stays expired and the money
 * goes back. The events arrive through the signed webhook.
 */

dataset('expired orders', [
    'time ran out' => ['checkout.session.expired', 'unpaid'],
    'an earlier payment failed' => ['checkout.session.async_payment_failed', 'failed'],
]);

describe('US5 AC3 payment for an expired order', function () {
    it('keeps the order expired, starts the refund and alerts once', function (
        string $endingType,
        string $endedPaymentStatus,
        string $paidType,
        int $amountCents,
    ) {
        $this->freezeSecond();
        Queue::fake([RefundOrder::class]);
        $order = reservedOrder();
        deliverSessionEvent($order, $endingType, 'evt_ending');

        $event = deliverPaidSession($order, sessionChanges: ['amount_total' => $amountCents], type: $paidType);

        expect($event->outcome)->toBe(PaymentEventOutcome::Processed);
        expect($order->fresh())
            ->status->toBe(OrderStatus::Expired)
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->stripe_payment_intent_id->toBe('pi_test_1')
            ->paid_at->toEqual(now())
            ->refund_requested_at->toEqual(now());

        $changes = OrderStatusChange::query()->where('payment_event_id', $event->id)->orderBy('id')->get();
        expect($changes->map(fn (OrderStatusChange $change): array => [$change->from_value, $change->to_value])->all())
            ->toBe([[$endedPaymentStatus, 'paid'], ['paid', 'refund_pending']]);
        expect($changes)->each(fn ($change) => $change
            ->order_id->toBe($order->id)
            ->actor_type->toBe(OrderActorType::Stripe)
            ->reason->toBe(OrderStatusReason::OrderNotPayable));

        expect(AdminAlert::query()->sole())
            ->type->toBe(AdminAlertType::AutoRefundOrderNotPayable)
            ->order_id->toBe($order->id)
            ->payment_event_id->toBe($event->id);
        expect(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(5)->reserved->toBe(0);
        expect(VendorLedgerEntry::query()->count())->toBe(0);
        expect(CartItem::query()->count())->toBe(1);
    })->with('expired orders')->with([
        'completed, right amount' => ['checkout.session.completed', 12900],
        'async payment succeeded, wrong amount' => ['checkout.session.async_payment_succeeded', 12901],
    ]);

    it('sends one refund job and changes nothing more when the payment is reported again', function (string $endingType) {
        Queue::fake([RefundOrder::class]);
        $order = reservedOrder();
        deliverSessionEvent($order, $endingType, 'evt_ending');
        deliverPaidSession($order, 'evt_paid_1');
        $refunding = $order->fresh()->getAttributes();
        $historyCount = OrderStatusChange::query()->count();

        deliverPaidSession($order, 'evt_paid_1');
        deliverPaidSession($order, 'evt_paid_1');
        $repeat = deliverPaidSession($order, 'evt_paid_2', ['payment_intent' => 'pi_test_2'], 'checkout.session.async_payment_succeeded');

        expect($repeat->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->getAttributes())->toBe($refunding)
            ->and(OrderStatusChange::query()->count())->toBe($historyCount)
            ->and(AdminAlert::query()->count())->toBe(1);
        Queue::assertPushedTimes(RefundOrder::class, 1);
        Queue::assertPushed(RefundOrder::class, fn (RefundOrder $job): bool => $job->order->is($order));
    })->with('expired orders');
});
