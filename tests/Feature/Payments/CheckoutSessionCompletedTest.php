<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Support\Facades\Log;

/*
 * The payment confirmation (FR-025, FR-028, FR-010): only a verified event confirms an order, and
 * it does so once. ProcessPaymentEvent runs the handler registered in config/commerce.php.
 */

/**
 * @param  array<string, mixed>  $sessionChanges  overrides of the Checkout Session in the payload
 */
function completedEventFor(Order $order, array $sessionChanges = [], string $type = 'checkout.session.completed'): PaymentEvent
{
    $event = PaymentEvent::factory()->checkoutCompleted($order)->make();
    $payload = $event->payload;
    $payload['type'] = $type;
    $payload['data']['object'] = [...$payload['data']['object'], ...$sessionChanges];
    $event->fill(['type' => $type, 'payload' => $payload])->save();

    return $event;
}

describe('US1 AC7 FR-025 payment confirmed', function () {
    it('confirms the order, commits the stock and credits the store once', function (string $eventType) {
        $this->freezeSecond();
        $order = reservedOrder();
        $event = completedEventFor($order, ['payment_intent' => 'pi_test_1'], $eventType);

        ProcessPaymentEvent::dispatchSync($event);

        expect($event->fresh()->outcome)->toBe(PaymentEventOutcome::Processed);
        expect($order->fresh())
            ->status->toBe(OrderStatus::Confirmed)
            ->payment_status->toBe(PaymentStatus::Paid)
            ->stripe_payment_intent_id->toBe('pi_test_1')
            ->and($order->fresh()->paid_at->equalTo(now()))->toBeTrue();
        expect(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(3)->reserved->toBe(0);
        expect(OrderStatusChange::query()->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn (OrderStatusChange $change): array => [$change->to_value, $change->actor_type, $change->payment_event_id])->all())
            ->toBe([
                ['confirmed', OrderActorType::Stripe, $event->id],
                ['paid', OrderActorType::Stripe, $event->id],
            ]);

        $credit = VendorLedgerEntry::query()->sole();
        expect($credit)
            ->type->toBe(LedgerEntryType::SaleCredit)
            ->store_id->toBe($order->store_id)
            ->order_id->toBe($order->id)
            ->amount_cents->toBe(12400)
            ->and($credit->available_at->equalTo(now()->addDays(7)))->toBeTrue();
    })->with([
        'completed' => ['checkout.session.completed'],
        'async payment succeeded' => ['checkout.session.async_payment_succeeded'],
    ]);

    it('removes only the ordered variants from that shopper\'s cart', function () {
        $order = reservedOrder();
        $orderedVariantId = $order->items()->value('variant_id');
        $laterAddition = CartItem::factory()->create([
            'user_id' => $order->user_id,
            'variant_id' => ProductVariant::factory()->for(Product::factory()->active()->state(['store_id' => $order->store_id])),
        ]);
        $otherStoreLine = CartItem::factory()->create(['user_id' => $order->user_id]);
        $otherShopperLine = CartItem::factory()->create(['variant_id' => $orderedVariantId]);

        ProcessPaymentEvent::dispatchSync(completedEventFor($order));

        expect(CartItem::query()->orderBy('id')->pluck('id')->all())
            ->toBe([$laterAddition->id, $otherStoreLine->id, $otherShopperLine->id]);
    });

    it('SC-004 changes nothing when Stripe delivers the event again', function () {
        $order = reservedOrder();

        deliverPaidSession($order);
        deliverPaidSession($order);

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(PaymentEvent::query()->sole()->outcome)->toBe(PaymentEventOutcome::Processed)
            ->and(OrderStatusChange::query()->count())->toBe(2)
            ->and(InventoryMovement::query()->where('type', InventoryMovementType::Commit)->count())->toBe(1)
            ->and(VendorLedgerEntry::query()->count())->toBe(1);
    });

    it('SC-004 ignores a second event for an order that is already confirmed', function () {
        $order = reservedOrder();
        ProcessPaymentEvent::dispatchSync(completedEventFor($order));
        $secondEvent = completedEventFor($order, type: 'checkout.session.async_payment_succeeded');

        ProcessPaymentEvent::dispatchSync($secondEvent);

        expect($secondEvent->fresh()->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and(OrderStatusChange::query()->count())->toBe(2)
            ->and(VendorLedgerEntry::query()->count())->toBe(1);
    });

    it('never refunds an order whose payment was already handled, whatever amount a second event names', function (
        OrderStatus $status,
        PaymentStatus $paymentStatus,
        int $amountCents,
    ) {
        $order = Order::factory()->create([
            'status' => $status,
            'payment_status' => $paymentStatus,
            'paid_at' => now(),
            'refunded_at' => $paymentStatus === PaymentStatus::Refunded ? now() : null,
            'stripe_checkout_session_id' => 'cs_own',
            'stripe_payment_intent_id' => 'pi_first',
        ]);
        $handled = $order->fresh()->getAttributes();
        Log::spy();

        $event = deliverPaidSession($order, sessionChanges: ['amount_total' => $amountCents]);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->getAttributes())->toBe($handled)
            ->and(OrderStatusChange::query()->count())->toBe(0)
            ->and(AdminAlert::query()->count())->toBe(0);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $event->id);
        Log::shouldNotHaveReceived('error');
    })->with([
        'confirmed' => [OrderStatus::Confirmed, PaymentStatus::Paid],
        'expired, refund pending' => [OrderStatus::Expired, PaymentStatus::RefundPending],
        'cancelled, refund pending' => [OrderStatus::Cancelled, PaymentStatus::RefundPending],
        'refunded' => [OrderStatus::Expired, PaymentStatus::Refunded],
        'refund failed' => [OrderStatus::Expired, PaymentStatus::RefundFailed],
    ])->with(['the right amount' => [12900], 'a wrong amount' => [12901]]);
});

describe('US1 FR-028 no money arrived', function () {
    it('changes nothing for a session that is not paid', function (OrderStatus $status) {
        $order = reservedOrder(['status' => $status]);
        $before = $order->getAttributes();
        Log::spy();

        $event = deliverPaidSession($order, sessionChanges: ['payment_status' => 'unpaid']);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->getAttributes())->toBe($before)
            ->and(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(5)->reserved->toBe(2)
            ->and(CartItem::query()->count())->toBe(1)
            ->and(AdminAlert::query()->count())->toBe(0);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $event->id);
        Log::shouldNotHaveReceived('error');
    })->with(['pending order' => [OrderStatus::PendingPayment], 'expired order' => [OrderStatus::Expired]]);
});

describe('US5 a payment that matches no order', function () {
    it('changes nothing and raises one alert with the order when the session is not the order\'s own', function (?string $ownSessionId) {
        $order = reservedOrder(['stripe_checkout_session_id' => $ownSessionId]);
        $before = $order->getAttributes();

        deliverPaidSession($order, sessionChanges: ['id' => 'cs_other']);
        $event = deliverPaidSession($order, sessionChanges: ['id' => 'cs_other']);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->getAttributes())->toBe($before)
            ->and(OrderStatusChange::query()->count())->toBe(0);
        expect(AdminAlert::query()->sole())
            ->type->toBe(AdminAlertType::WebhookProcessingFailed)
            ->order_id->toBe($order->id)
            ->payment_event_id->toBe($event->id);
    })->with(['another session' => ['cs_own'], 'no session saved for the order' => [null]]);

    it('raises one alert without an order when the order is unknown', function () {
        $order = reservedOrder();

        deliverPaidSession($order, sessionChanges: ['metadata' => []]);
        $event = deliverPaidSession($order, sessionChanges: ['metadata' => []]);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
        expect(AdminAlert::query()->sole())
            ->type->toBe(AdminAlertType::WebhookProcessingFailed)
            ->order_id->toBeNull()
            ->payment_event_id->toBe($event->id);
    });

    it('logs an error but raises no alert when the other session is not paid', function () {
        $order = reservedOrder();
        Log::spy();

        $event = deliverPaidSession($order, sessionChanges: ['id' => 'cs_other', 'payment_status' => 'unpaid']);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and(AdminAlert::query()->count())->toBe(0);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $event->id);
    });
});
