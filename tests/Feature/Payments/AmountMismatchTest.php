<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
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
 * A payment that is not the order's total (US-CHK-05): the order is cancelled, its stock is free
 * again and the money goes back. The events arrive through the signed webhook.
 */

describe('US5 AC4 payment of a wrong amount', function () {
    it('cancels the order, releases its stock, starts the refund and alerts once', function (string $type, array $sessionChanges) {
        $this->freezeSecond();
        Queue::fake([RefundOrder::class]);
        $order = reservedOrder();

        $event = deliverPaidSession($order, sessionChanges: $sessionChanges, type: $type);

        expect($event->outcome)->toBe(PaymentEventOutcome::Processed);
        expect($order->fresh())
            ->status->toBe(OrderStatus::Cancelled)
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->stripe_payment_intent_id->toBe('pi_test_1')
            ->cancelled_at->toEqual(now())
            ->paid_at->toEqual(now())
            ->refund_requested_at->toEqual(now());

        $changes = OrderStatusChange::query()->where('order_id', $order->id)->orderBy('id')->get();
        expect($changes->map(fn (OrderStatusChange $change): array => [$change->from_value, $change->to_value])->all())
            ->toBe([['pending_payment', 'cancelled'], ['unpaid', 'paid'], ['paid', 'refund_pending']]);
        expect($changes)->each(fn ($change) => $change
            ->actor_type->toBe(OrderActorType::Stripe)
            ->reason->toBe(OrderStatusReason::AmountMismatch)
            ->payment_event_id->toBe($event->id));

        expect(AdminAlert::query()->sole())
            ->type->toBe(AdminAlertType::AutoRefundAmountMismatch)
            ->order_id->toBe($order->id)
            ->payment_event_id->toBe($event->id);
        expect(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(5)->reserved->toBe(0);
        expect(VendorLedgerEntry::query()->count())->toBe(0);
        expect(CartItem::query()->count())->toBe(1);
    })->with([
        'one cent too little' => ['checkout.session.completed', ['amount_total' => 12899]],
        'one cent too much' => ['checkout.session.completed', ['amount_total' => 12901]],
        'another currency' => ['checkout.session.completed', ['currency' => 'eur']],
        'async payment succeeded' => ['checkout.session.async_payment_succeeded', ['amount_total' => 12899]],
    ]);

    it('sends one refund job and changes nothing more for later events, whatever they report', function () {
        Queue::fake([RefundOrder::class]);
        $order = reservedOrder();
        $wrongAmount = ['amount_total' => 12899];
        deliverPaidSession($order, 'evt_paid_1', $wrongAmount);
        $refunding = $order->fresh()->getAttributes();

        deliverPaidSession($order, 'evt_paid_1', $wrongAmount);
        deliverPaidSession($order, 'evt_paid_1', $wrongAmount);
        $laterEvents = [
            deliverPaidSession($order, 'evt_paid_2', $wrongAmount),
            deliverPaidSession($order, 'evt_paid_3', type: 'checkout.session.async_payment_succeeded'),
            deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired'),
            deliverSessionEvent($order, 'checkout.session.async_payment_failed', 'evt_failed'),
        ];

        expect($laterEvents)->each(fn ($event) => $event->outcome->toBe(PaymentEventOutcome::Ignored))
            ->and($order->fresh()->getAttributes())->toBe($refunding)
            ->and(OrderStatusChange::query()->count())->toBe(3)
            ->and(InventoryMovement::query()->where('type', InventoryMovementType::Release)->count())->toBe(1)
            ->and(AdminAlert::query()->count())->toBe(1);
        Queue::assertPushedTimes(RefundOrder::class, 1);
        Queue::assertPushed(RefundOrder::class, fn (RefundOrder $job): bool => $job->order->is($order));
    });
});
