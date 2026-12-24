<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\StripeGateway;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

/*
 * Cancelling a paid order that is not started (US-ORD-03): the statuses, the stock and the ledger change
 * in one transaction, and the refund and the storefront follow the commit.
 */

/**
 * Cancels as the side, by default as the order's shopper.
 */
function cancelOrder(Order $order, OrderActorType $side = OrderActorType::Customer, ?int $actorId = null): Order
{
    return app(CancelPaidOrder::class)->handle($order, $side, $actorId ?? $order->user_id);
}

function expectRefusedCancel(Closure $cancel): void
{
    expect($cancel)->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::OrderNotCancellable));
}

/**
 * Everything a cancellation writes or queues. Refund jobs are counted only while their queue is faked.
 *
 * @return array<string, mixed>
 */
function cancellationFootprint(Order $order): array
{
    return [
        'order' => $order->fresh()->getAttributes(),
        'history rows' => OrderStatusChange::query()->where('order_id', $order->id)->count(),
        'restocks' => InventoryMovement::query()->where('order_id', $order->id)->where('type', InventoryMovementType::Restock)->count(),
        'on hand' => ProductVariant::query()->whereIn('id', $order->items()->select('variant_id'))->orderBy('id')->pluck('on_hand')->all(),
        'ledger' => VendorLedgerEntry::query()->where('order_id', $order->id)->orderBy('id')->pluck('amount_cents')->all(),
        'refund jobs' => Queue::pushed(RefundOrder::class)->count(),
    ];
}

/**
 * A report from Stripe about a refund of paidOrder()'s payment, by default of the whole of it and asked
 * for by the platform.
 *
 * @param  array<string, mixed>  $refundChanges
 */
function deliverRefundReport(Order $order, string $status, array $refundChanges = [], string $eventId = 'evt_refund_1'): PaymentEvent
{
    return deliverStripeEvent('refund.updated', $eventId, [
        'id' => 're_ours',
        'object' => 'refund',
        'amount' => 12900,
        'currency' => 'usd',
        'payment_intent' => 'pi_test_1',
        'status' => $status,
        'failure_reason' => null,
        'metadata' => ['order_id' => (string) $order->id],
        ...$refundChanges,
    ]);
}

describe('US-ORD-03 cancelling a paid order', function () {
    beforeEach(function () {
        Queue::fake([RefundOrder::class, RevalidateStorefront::class]);
    });

    it('cancels for each side, returns the items, takes the share back and queues the refund', function (
        OrderActorType $side,
        OrderStatusReason $reason,
    ) {
        $this->freezeSecond();
        $order = paidOrder();
        $actor = User::factory()->create();

        $cancelled = cancelOrder($order, $side, $actor->id);

        expect($cancelled)
            ->status->toBe(OrderStatus::Cancelled)
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->fulfillment_status->toBe(FulfillmentStatus::Unfulfilled)
            ->cancelled_at->toEqual(now())
            ->refund_requested_at->toEqual(now());
        expect(OrderStatusChange::query()->where('order_id', $order->id)->where('reason', $reason)->orderBy('id')->get())
            ->toHaveCount(2)
            ->each(fn ($change) => $change->actor_type->toBe($side)->actor_id->toBe($actor->id));
        expect(InventoryMovement::query()->where('order_id', $order->id)->where('type', InventoryMovementType::Restock)->sole())
            ->on_hand_delta->toBe(2)
            ->on_hand_after->toBe(5)
            ->actor_type->toBe($side)
            ->actor_id->toBe($actor->id);
        expect(cancellationFootprint($order)['ledger'])->toBe([12400, -12400]);
        Queue::assertPushed(RefundOrder::class, fn (RefundOrder $job) => $job->order->is($order));
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job) => $job->tags === ["store:{$order->store_id}"]);
    })->with([
        'the shopper' => [OrderActorType::Customer, OrderStatusReason::CustomerCancelled],
        'the seller' => [OrderActorType::Vendor, OrderStatusReason::VendorCancelled],
        'an admin' => [OrderActorType::Admin, OrderStatusReason::AdminCancelled],
    ]);

    it('refuses an order that is not paid and unstarted, and changes nothing', function (Closure $makeOrder) {
        $order = $makeOrder();
        $before = cancellationFootprint($order);

        expectRefusedCancel(fn () => cancelOrder($order));

        expect(cancellationFootprint($order))->toBe($before);
    })->with([
        'waiting for payment' => [fn () => reservedOrder()],
        'expired' => [fn () => Order::factory()->expired()->create()],
        'processing' => [fn () => advanceDelivery(paidOrder(), FulfillmentStatus::Processing)],
        'shipped' => [fn () => advanceDelivery(paidOrder(), FulfillmentStatus::Shipped)],
        'delivered' => [fn () => advanceDelivery(paidOrder(), FulfillmentStatus::Delivered)],
        'refunding a late payment' => [fn () => tap(reservedOrder(), function (Order $order): void {
            deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired');
            deliverPaidSession($order);
        })],
        'cancelled for a wrong amount' => [fn () => tap(
            reservedOrder(),
            fn (Order $order) => deliverPaidSession($order, sessionChanges: ['amount_total' => 100]),
        )],
    ]);

    it('decides from the order in the database, not from the copy passed in', function () {
        $order = paidOrder();
        $staleCopy = Order::query()->findOrFail($order->id);
        advanceDelivery($order, FulfillmentStatus::Processing);

        expectRefusedCancel(fn () => cancelOrder($staleCopy));

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
    });

    it('returns the order unchanged when the side that cancelled asks again, however the refund went', function (?PaymentStatus $refundResult) {
        $order = paidOrder();
        $staleCopy = Order::query()->findOrFail($order->id);
        cancelOrder($order, OrderActorType::Admin, User::factory()->create()->id);

        if ($refundResult !== null) {
            app(TransitionOrder::class)->handle($order, new OrderTransition(paymentStatus: $refundResult));
        }

        $before = cancellationFootprint($order);

        $repeated = cancelOrder($staleCopy, OrderActorType::Admin, User::factory()->create()->id);

        expect($repeated->status)->toBe(OrderStatus::Cancelled)
            ->and(cancellationFootprint($order))->toBe($before)
            ->and($before['restocks'])->toBe(1)
            ->and($before['ledger'])->toBe([12400, -12400])
            ->and($before['refund jobs'])->toBe(1);
    })->with([
        'still refunding' => [null],
        'refunded' => [PaymentStatus::Refunded],
        'refund failed' => [PaymentStatus::RefundFailed],
    ]);

    it('tells another side that the order cannot be cancelled', function (OrderActorType $first, OrderActorType $second) {
        $order = paidOrder();
        cancelOrder($order, $first);
        $before = cancellationFootprint($order);

        expectRefusedCancel(fn () => cancelOrder($order->fresh(), $second));

        expect(cancellationFootprint($order))->toBe($before);
    })->with([
        'the seller after the shopper' => [OrderActorType::Customer, OrderActorType::Vendor],
        'an admin after the seller' => [OrderActorType::Vendor, OrderActorType::Admin],
        'the shopper after an admin' => [OrderActorType::Admin, OrderActorType::Customer],
    ]);

    it('keeps the share taken back when the refund fails', function () {
        $order = paidOrder();
        cancelOrder($order);

        deliverRefundReport($order, 'failed', ['failure_reason' => 'declined']);

        expect($order->fresh()->payment_status)->toBe(PaymentStatus::RefundFailed)
            ->and(cancellationFootprint($order)['ledger'])->toBe([12400, -12400]);
    });
});

describe('a cancellation that cannot finish', function () {
    beforeEach(function () {
        Queue::fake([RefundOrder::class, RevalidateStorefront::class]);
    });

    it('undoes the lines already returned when a later line fails', function () {
        $order = reservedOrder();
        $secondVariant = ProductVariant::factory()
            ->for(Product::factory()->active()->state(['store_id' => $order->store_id]))
            ->withStock(5)
            ->create();
        OrderItem::factory()->for($order)->create(['variant_id' => $secondVariant->id]);
        app(ReserveStock::class)->handle($order, OrderActorType::Customer, $order->user_id);
        deliverPaidSession($order);
        // One more unit does not fit in the column, so returning the second line fails after the first.
        $secondVariant->forceFill(['on_hand' => 2147483647])->save();
        $before = cancellationFootprint($order);

        expect(fn () => cancelOrder($order->fresh()))->toThrow(QueryException::class, 'out of range');

        expect(cancellationFootprint($order))->toBe($before);
        Queue::assertNotPushed(RevalidateStorefront::class);
    });

    it('undoes the statuses and the stock when the share cannot be taken back', function () {
        $order = paidOrder();
        $before = cancellationFootprint($order);
        // The database refuses the next ledger entry, the debit. Undone with the test's transaction.
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION refuse_ledger_entry() RETURNS trigger LANGUAGE plpgsql
                AS $$ BEGIN RAISE EXCEPTION 'ledger unavailable'; END $$;
            CREATE TRIGGER refuse_ledger_entry BEFORE INSERT ON vendor_ledger_entries
                FOR EACH ROW EXECUTE FUNCTION refuse_ledger_entry();
            SQL);

        expect(fn () => cancelOrder($order))->toThrow(QueryException::class, 'ledger unavailable');

        expect(cancellationFootprint($order))->toBe($before);
        Queue::assertNotPushed(RevalidateStorefront::class);
    });
});

describe('the refund request of a cancelled order', function () {
    it('is sent once, after the commit', function () {
        $order = paidOrder();
        // RefreshDatabase wraps the test in a transaction, so "outside" is the level seen here.
        $outsideLevel = DB::transactionLevel();
        $levels = [];
        $answer = function () use (&$levels): string {
            $levels[] = DB::transactionLevel();

            return 're_ours';
        };
        $this->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createRefund')->once()->andReturnUsing($answer));

        cancelOrder($order);

        expect($levels)->toBe([$outsideLevel])
            ->and($order->fresh()->stripe_refund_id)->toBe('re_ours');
    });

    it('is not sent when the surrounding transaction rolls back', function () {
        Queue::fake([RevalidateStorefront::class]);
        $order = paidOrder();
        $this->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldNotReceive('createRefund'));

        expect(fn () => DB::transaction(function () use ($order): void {
            cancelOrder($order);

            throw new RuntimeException('Crashed before the commit.');
        }))->toThrow(RuntimeException::class, 'Crashed before the commit.');

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
        Queue::assertNotPushed(RevalidateStorefront::class);
    });
});

describe('an order refunded by hand in Stripe while it was still paid', function () {
    beforeEach(function () {
        Queue::fake([RefundOrder::class]);
    });

    it('is cancelled after a full refund and waits, with an alert, when Stripe refuses a second one', function () {
        $order = paidOrder();
        $handMade = deliverRefundReport($order, 'succeeded', ['id' => 're_hand_made', 'metadata' => []]);
        cancelOrder($order);
        $this->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createRefund')->once()
            ->andThrow(new PaymentProviderUnavailable));
        $job = Queue::pushed(RefundOrder::class)->sole();

        expect(fn () => $job->handle(app(StripeGateway::class)))->toThrow(PaymentProviderUnavailable::class);
        $job->failed();

        expect($handMade->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh())
            ->status->toBe(OrderStatus::Cancelled)
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->stripe_refund_id->toBeNull()
            ->and(cancellationFootprint($order))
            ->toMatchArray(['restocks' => 1, 'on hand' => [5], 'ledger' => [12400, -12400]])
            ->and(AdminAlert::query()->sole()->type)->toBe(AdminAlertType::RefundFailed);
    });

    it('is refunded once Stripe reports the full refund again after the cancellation', function () {
        $order = paidOrder();
        deliverRefundReport($order, 'succeeded', ['id' => 're_hand_made', 'metadata' => []]);
        cancelOrder($order);

        deliverRefundReport($order, 'succeeded', ['id' => 're_hand_made', 'metadata' => []], 'evt_refund_2');
        $this->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldNotReceive('createRefund'));
        Queue::pushed(RefundOrder::class)->sole()->handle(app(StripeGateway::class));

        expect($order->fresh())
            ->payment_status->toBe(PaymentStatus::Refunded)
            ->stripe_refund_id->toBe('re_hand_made');
    });

    it('gets the rest back after a partial refund, which alone never settles it', function () {
        $order = paidOrder();
        $partialRefund = ['id' => 're_hand_made', 'amount' => 5000, 'metadata' => []];
        deliverRefundReport($order, 'succeeded', $partialRefund);
        cancelOrder($order);

        deliverRefundReport($order, 'succeeded', $partialRefund, 'evt_refund_2');
        $afterTheLateReport = $order->fresh()->payment_status;
        $this->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createRefund')->once()->andReturn('re_ours'));
        Queue::pushed(RefundOrder::class)->sole()->handle(app(StripeGateway::class));
        deliverRefundReport($order, 'succeeded', ['amount' => 7900], 'evt_refund_3');

        expect($afterTheLateReport)->toBe(PaymentStatus::RefundPending)
            ->and($order->fresh())
            ->payment_status->toBe(PaymentStatus::Refunded)
            ->stripe_refund_id->toBe('re_ours')
            ->and(cancellationFootprint($order))
            ->toMatchArray(['restocks' => 1, 'on hand' => [5], 'ledger' => [12400, -12400]]);
    });
});
