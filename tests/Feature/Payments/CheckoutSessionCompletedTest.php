<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;

/*
 * The payment confirmation (FR-025, FR-028, FR-010): only a verified event confirms an order, and
 * it does so once. ProcessPaymentEvent runs the handler registered in config/commerce.php.
 */

/**
 * A pending order for 2 of 5 units, reserved, with the same line still in the shopper's cart.
 */
function reservedOrder(): Order
{
    $order = Order::factory()->pendingPayment()->create(['grand_total_cents' => 12900, 'platform_fee_cents' => 500]);
    $variant = ProductVariant::factory()
        ->for(Product::factory()->active()->state(['store_id' => $order->store_id]))
        ->withStock(5)
        ->create();
    OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => 2]);
    CartItem::factory()->create(['user_id' => $order->user_id, 'variant_id' => $variant->id, 'quantity' => 2]);
    app(ReserveStock::class)->handle($order, OrderActorType::Customer, $order->user_id);

    return $order->refresh();
}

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
        config(['services.stripe.webhook_secret' => 'whsec_platform']);
        $order = reservedOrder();
        $payload = json_encode([
            'id' => 'evt_paid_1',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'created' => now()->timestamp,
            'livemode' => false,
            'data' => ['object' => [
                'id' => 'cs_test_1',
                'object' => 'checkout.session',
                'amount_total' => 12900,
                'payment_status' => 'paid',
                'payment_intent' => 'pi_test_1',
                'metadata' => ['order_id' => (string) $order->id],
            ]],
        ]);
        $deliver = fn () => $this->call('POST', '/api/webhooks/stripe', server: [
            'HTTP_STRIPE_SIGNATURE' => stripeSignature($payload, 'whsec_platform'),
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload);

        $deliver()->assertOk();
        $deliver()->assertOk();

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
});

describe('US1 FR-028 payment not accepted', function () {
    it('leaves the order pending', function (array $sessionChanges) {
        $order = reservedOrder();
        $event = completedEventFor($order, $sessionChanges);

        ProcessPaymentEvent::dispatchSync($event);

        expect($event->fresh()->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
            ->and(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(5)->reserved->toBe(2)
            ->and(VendorLedgerEntry::query()->count())->toBe(0)
            ->and(CartItem::query()->count())->toBe(1);
    })->with([
        'session completed but not paid yet' => [['payment_status' => 'unpaid']],
        'amount differs from the order total' => [['amount_total' => 12899]],
    ]);

    it('ignores an event that names no known order', function () {
        $event = PaymentEvent::factory()->checkoutCompleted(Order::factory()->make(['number' => 'CH-000000']))->create(['order_id' => null, 'store_id' => null]);

        ProcessPaymentEvent::dispatchSync($event);

        expect($event->fresh()->outcome)->toBe(PaymentEventOutcome::Ignored);
    });
});
