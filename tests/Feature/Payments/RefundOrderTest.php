<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Actions\CommitStock;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Actions\RefundUnacceptedPayment;
use App\Domain\Payments\Data\RefundRequest;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

/*
 * The refund of a whole payment (FR-032, FR-034, US-ORD-03 AC3): RefundOrder asks Stripe once, and only
 * Stripe's refund events decide how it ended. The events arrive through the signed webhook.
 */

/**
 * An expired order that was paid late, by default with its total. Its RefundOrder job is queued, not run.
 */
function orderAwaitingRefund(int $paidCents = 12900): Order
{
    Queue::fake([RefundOrder::class]);
    $order = reservedOrder();
    deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired');
    deliverPaidSession($order, sessionChanges: ['amount_total' => $paidCents]);

    return $order->refresh();
}

/**
 * Delivers an event about the refund that RefundOrder requested for the order.
 *
 * @param  array<string, mixed>  $refundChanges
 */
function deliverRefund(
    Order $order,
    string $status,
    string $eventId = 'evt_refund_1',
    array $refundChanges = [],
    string $type = 'refund.updated',
): PaymentEvent {
    return deliverStripeEvent($type, $eventId, [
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

/**
 * Delivers an event about a refund that somebody made in Stripe's dashboard, so without our metadata.
 *
 * @param  array<string, mixed>  $refundChanges
 */
function deliverHandMadeRefund(
    Order $order,
    string $status,
    string $eventId = 'evt_hand_made_1',
    array $refundChanges = [],
): PaymentEvent {
    return deliverRefund($order, $status, $eventId, ['id' => 're_hand_made', 'metadata' => [], ...$refundChanges]);
}

/**
 * @param  Closure(RefundRequest): string  $answer
 */
function whenStripeIsAskedToRefund(Closure $answer): void
{
    test()->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createRefund')->once()->andReturnUsing($answer));
}

function expectNoRefundRequest(): void
{
    test()->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldNotReceive('createRefund'));
}

function expectIgnoredWithError(PaymentEvent $event): void
{
    expect($event->outcome)->toBe(PaymentEventOutcome::Ignored);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $event->id);
}

describe('FR-034 the refund request', function () {
    it('is sent once after the commit, saves the refund id and leaves the payment status to Stripe\'s events', function () {
        $order = reservedOrder();
        deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired');
        // RefreshDatabase wraps the test in a transaction, so "outside" is the level seen here.
        $outsideLevel = DB::transactionLevel();
        $seen = [];
        whenStripeIsAskedToRefund(function (RefundRequest $request) use (&$seen): string {
            $seen = [$request->idempotencyKey, $request->paymentIntentId, DB::transactionLevel()];

            return 're_ours';
        });

        deliverPaidSession($order);

        expect($seen)->toBe(["refund-order-{$order->id}", 'pi_test_1', $outsideLevel])
            ->and($order->fresh())
            ->stripe_refund_id->toBe('re_ours')
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->refunded_at->toBeNull();
    });

    it('is not sent when the transaction that asked for it rolls back', function () {
        $order = reservedOrder();
        deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired');
        $paidEvent = PaymentEvent::factory()->checkoutCompleted($order)->create();
        expectNoRefundRequest();

        expect(fn () => DB::transaction(function () use ($order, $paidEvent): void {
            app(RefundUnacceptedPayment::class)->handle($order->fresh(), OrderStatusReason::OrderNotPayable, $paidEvent);

            throw new RuntimeException('Crashed before the commit.');
        }))->toThrow(RuntimeException::class, 'Crashed before the commit.');

        expect($order->fresh()->payment_status)->toBe(PaymentStatus::Unpaid);
    });

    it('is not sent for an order that needs no refund request', function (array $attributes) {
        $order = Order::factory()->create(['paid_at' => now(), 'stripe_payment_intent_id' => 'pi_test_1', ...$attributes]);
        $before = $order->fresh()->getAttributes();
        expectNoRefundRequest();

        (new RefundOrder($order))->handle(app(StripeGateway::class));

        expect($order->fresh()->getAttributes())->toBe($before);
    })->with([
        'paid and confirmed' => [['status' => OrderStatus::Confirmed, 'payment_status' => PaymentStatus::Paid]],
        'refund already requested' => [['status' => OrderStatus::Expired, 'payment_status' => PaymentStatus::RefundPending, 'stripe_refund_id' => 're_ours']],
        'refunded' => [fn () => ['status' => OrderStatus::Expired, 'payment_status' => PaymentStatus::Refunded, 'refunded_at' => now()]],
        'refund failed' => [['status' => OrderStatus::Expired, 'payment_status' => PaymentStatus::RefundFailed]],
    ]);

    it('checks the order as it is now, not as it was when the job was queued', function () {
        $order = orderAwaitingRefund();
        $job = new RefundOrder(Order::query()->findOrFail($order->id));
        deliverRefund($order, 'pending');
        expectNoRefundRequest();

        $job->handle(app(StripeGateway::class));

        expect($order->fresh()->stripe_refund_id)->toBe('re_ours');
    });

    it('keeps the refund that a webhook saved while Stripe was answering', function () {
        $order = orderAwaitingRefund();
        whenStripeIsAskedToRefund(function () use ($order): string {
            deliverHandMadeRefund($order, 'succeeded');

            return 're_ours';
        });

        (new RefundOrder($order))->handle(app(StripeGateway::class));

        expect($order->fresh())
            ->stripe_refund_id->toBe('re_hand_made')
            ->payment_status->toBe(PaymentStatus::Refunded);
    });

    it('is queued with 5 tries and a backoff', function () {
        config(['queue.default' => 'database']);

        RefundOrder::dispatch(Order::factory()->create());

        $payload = json_decode(DB::table('jobs')->sole()->payload, true);
        expect($payload['maxTries'])->toBe(5)
            ->and($payload['backoff'])->toBe('10,30,60,120');
    });
});

describe('a refund request that keeps failing', function () {
    it('raises one alert and leaves the order waiting, however often it fails', function () {
        $order = orderAwaitingRefund();

        (new RefundOrder($order))->failed();
        (new RefundOrder($order))->failed();

        expect($order->fresh()->payment_status)->toBe(PaymentStatus::RefundPending);
        expect(AdminAlert::query()->where('type', AdminAlertType::RefundFailed)->sole())
            ->order_id->toBe($order->id)
            ->message->toContain('keeps failing', 'Stripe may have made the refund');
    });

    it('raises no alert when a webhook has already reported the refund', function () {
        $order = orderAwaitingRefund();
        deliverRefund($order, 'pending');

        (new RefundOrder($order))->failed();

        expect(AdminAlert::query()->where('type', AdminAlertType::RefundFailed)->count())->toBe(0);
    });
});

describe('US-ORD-03 AC3 the result of our refund', function () {
    it('saves the refund and moves the payment as Stripe reports, without a ledger entry', function (
        string $type,
        string $refundStatus,
        ?string $stripeReason,
        PaymentStatus $endStatus,
        ?string $savedReason,
    ) {
        $this->freezeSecond();
        $order = orderAwaitingRefund();

        $event = deliverRefund($order, $refundStatus, refundChanges: ['failure_reason' => $stripeReason], type: $type);

        expect($event->outcome)->toBe(PaymentEventOutcome::Processed)
            ->and($order->fresh())
            ->status->toBe(OrderStatus::Expired)
            ->payment_status->toBe($endStatus)
            ->stripe_refund_id->toBe('re_ours')
            ->refund_failure_reason->toBe($savedReason)
            ->and($order->fresh()->refunded_at?->equalTo(now()))->toBe($endStatus === PaymentStatus::Refunded ? true : null)
            ->and(VendorLedgerEntry::query()->count())->toBe(0);
    })->with([
        'pending' => ['refund.created', 'pending', null, PaymentStatus::RefundPending, null],
        'requires action' => ['refund.updated', 'requires_action', null, PaymentStatus::RefundPending, null],
        'succeeded at once' => ['refund.created', 'succeeded', null, PaymentStatus::Refunded, null],
        'succeeded later' => ['refund.updated', 'succeeded', null, PaymentStatus::Refunded, null],
        'failed' => ['refund.failed', 'failed', 'lost_or_stolen_card', PaymentStatus::RefundFailed, 'lost_or_stolen_card'],
        'canceled' => ['refund.updated', 'canceled', null, PaymentStatus::RefundFailed, 'canceled'],
    ]);

    it('links the event in the history as Stripe\'s own step', function () {
        $order = orderAwaitingRefund();

        $event = deliverRefund($order, 'succeeded');

        expect(OrderStatusChange::query()->where('payment_event_id', $event->id)->sole())
            ->from_value->toBe('refund_pending')
            ->to_value->toBe('refunded')
            ->actor_type->toBe(OrderActorType::Stripe);
    });

    it('moves a refunded order to refund_failed and alerts once when the refund fails after it succeeded', function () {
        $order = orderAwaitingRefund();
        deliverRefund($order, 'succeeded', 'evt_refund_1');

        $event = deliverRefund($order, 'failed', 'evt_refund_2', ['failure_reason' => 'expired_or_canceled_card'], 'refund.failed');
        deliverRefund($order, 'failed', 'evt_refund_3', ['failure_reason' => 'expired_or_canceled_card']);

        expect($order->fresh())
            ->payment_status->toBe(PaymentStatus::RefundFailed)
            ->refund_failure_reason->toBe('expired_or_canceled_card');
        expect(AdminAlert::query()->where('type', AdminAlertType::RefundFailed)->sole())
            ->order_id->toBe($order->id)
            ->payment_event_id->toBe($event->id)
            ->message->toContain('expired_or_canceled_card');
    });

    it('changes nothing for a repeated or late event and logs it as info', function (string $endStatus, string $lateStatus) {
        $order = orderAwaitingRefund();
        deliverRefund($order, $endStatus, 'evt_refund_1');
        $ended = $order->fresh()->getAttributes();
        $historyCount = OrderStatusChange::query()->count();
        $alertCount = AdminAlert::query()->count();
        Log::spy();

        deliverRefund($order, $endStatus, 'evt_refund_1');
        $late = deliverRefund($order, $lateStatus, 'evt_refund_2');

        expect($late->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and($order->fresh()->getAttributes())->toBe($ended)
            ->and(OrderStatusChange::query()->count())->toBe($historyCount)
            ->and(AdminAlert::query()->count())->toBe($alertCount);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $late->id);
        Log::shouldNotHaveReceived('error');
    })->with([
        'pending after succeeded' => ['succeeded', 'pending'],
        'succeeded twice' => ['succeeded', 'succeeded'],
        'pending after failed' => ['failed', 'pending'],
        'succeeded after failed' => ['failed', 'succeeded'],
        'failed twice' => ['failed', 'failed'],
        'canceled after failed' => ['failed', 'canceled'],
    ]);

    it('stays waiting when Stripe reports the pending refund again', function () {
        $order = orderAwaitingRefund();
        deliverRefund($order, 'pending', 'evt_refund_1', type: 'refund.created');
        $waiting = $order->fresh()->getAttributes();

        deliverRefund($order, 'pending', 'evt_refund_2');

        expect($order->fresh()->getAttributes())->toBe($waiting);
    });
});

describe('a refund made by hand in Stripe', function () {
    it('counts when it gives back everything that was paid', function (int $paidCents) {
        $order = orderAwaitingRefund($paidCents);

        $event = deliverHandMadeRefund($order, 'succeeded', refundChanges: ['amount' => $paidCents]);

        expect($event->outcome)->toBe(PaymentEventOutcome::Processed)
            ->and($order->fresh())
            ->payment_status->toBe(PaymentStatus::Refunded)
            ->stripe_refund_id->toBe('re_hand_made');
    })->with(['the total was paid' => [12900], 'a wrong amount was paid' => [12950]]);

    it('is followed to its end once it is saved', function () {
        $order = orderAwaitingRefund();
        deliverHandMadeRefund($order, 'pending', 'evt_hand_made_1');

        deliverHandMadeRefund($order, 'failed', 'evt_hand_made_2', ['failure_reason' => 'declined']);

        expect($order->fresh())
            ->payment_status->toBe(PaymentStatus::RefundFailed)
            ->refund_failure_reason->toBe('declined');
    });

    it('is ignored and logged as an error when it does not settle the order', function (
        int $paidCents,
        string $refundStatus,
        array $refundChanges,
    ) {
        $order = orderAwaitingRefund($paidCents);
        $waiting = $order->getAttributes();
        Log::spy();

        $event = deliverHandMadeRefund($order, $refundStatus, refundChanges: $refundChanges);

        expectIgnoredWithError($event);
        expect($event->order_id)->toBe($order->id)
            ->and($order->fresh()->getAttributes())->toBe($waiting);
    })->with([
        'partial' => [12900, 'succeeded', ['amount' => 12899]],
        'the total, although another amount was paid' => [12950, 'succeeded', ['amount' => 12900]],
        'another currency' => [12900, 'succeeded', ['currency' => 'eur']],
        'already failed' => [12900, 'failed', []],
        'already canceled' => [12900, 'canceled', []],
    ]);
});

describe('a refund that does not count for the order', function () {
    it('is ignored and logged as an error when another refund is already saved', function () {
        $order = orderAwaitingRefund();
        deliverRefund($order, 'succeeded');
        $refunded = $order->fresh()->getAttributes();
        Log::spy();

        $event = deliverRefund($order, 'failed', 'evt_refund_2', ['id' => 're_other']);

        expectIgnoredWithError($event);
        expect($order->fresh()->getAttributes())->toBe($refunded);
    });

    it('is ignored and logged as an error when it returns another payment', function () {
        $order = orderAwaitingRefund();
        $waiting = $order->getAttributes();
        Log::spy();

        $event = deliverRefund($order, 'succeeded', refundChanges: ['payment_intent' => 'pi_other']);

        expectIgnoredWithError($event);
        expect($order->fresh()->getAttributes())->toBe($waiting);
    });

    it('is ignored and logged as an error when the order waits for no refund', function (array $refundChanges) {
        $order = reservedOrder();
        deliverPaidSession($order);
        $confirmed = $order->fresh()->getAttributes();
        Log::spy();

        $event = deliverRefund($order, 'succeeded', refundChanges: $refundChanges);

        expectIgnoredWithError($event);
        expect($order->fresh()->getAttributes())->toBe($confirmed);
    })->with(['naming the order' => [[]], 'made by hand' => [['metadata' => []]]]);

    it('is ignored and logged as an error when no order is known', function () {
        Log::spy();

        $event = deliverRefund(Order::factory()->create(), 'succeeded', refundChanges: ['metadata' => []]);

        expectIgnoredWithError($event);
        expect($event->order_id)->toBeNull();
    });

    it('is ignored and logged as an error when its status is unknown', function () {
        $order = orderAwaitingRefund();
        $waiting = $order->getAttributes();
        Log::spy();

        $event = deliverRefund($order, 'a_new_status');

        expectIgnoredWithError($event);
        expect($order->fresh()->getAttributes())->toBe($waiting);
    });
});

/**
 * A paid order as the demo's sample data has it: confirmed, its stock taken and its store credited, but
 * with no payment at Stripe. In another store the same is an order that lost its payment id.
 */
function orderWithoutPayment(bool $isDemoStore = true): Order
{
    $order = reservedOrder([
        'store_id' => Store::factory()->sellable()->state(['is_demo' => $isDemoStore]),
        'stripe_checkout_session_id' => null,
        'checkout_url' => null,
    ]);
    app(CommitStock::class)->handle($order);
    app(TransitionOrder::class)->handle($order, new OrderTransition(
        status: OrderStatus::Confirmed,
        paymentStatus: PaymentStatus::Paid,
        actorType: OrderActorType::Stripe,
    ));
    app(RecordSaleCredit::class)->handle($order);

    return $order->refresh();
}

function cancelByShopper(Order $order): TestResponse
{
    Sanctum::actingAs($order->user);

    return test()->postJson("/api/orders/{$order->number}/cancel");
}

describe('cancelling a sample order of the demo store', function () {
    it('marks it refunded by the system, without Stripe, an email or an alert', function (
        Closure $cancel,
        OrderActorType $side,
    ) {
        $this->freezeSecond();
        Mail::fake();
        $order = orderWithoutPayment();
        expectNoRefundRequest();

        $cancel($order)->assertOk();

        expect($order->fresh())
            ->status->toBe(OrderStatus::Cancelled)
            ->payment_status->toBe(PaymentStatus::Refunded)
            ->stripe_refund_id->toBeNull()
            ->refunded_at->toEqual(now());
        expect(OrderStatusChange::query()->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn (OrderStatusChange $change): array => [$change->to_value, $change->actor_type])->all())
            ->toBe([
                ['confirmed', OrderActorType::Stripe],
                ['paid', OrderActorType::Stripe],
                ['cancelled', $side],
                ['refund_pending', $side],
                ['refunded', OrderActorType::System],
            ]);
        expect(ProductVariant::query()->find($order->items()->value('variant_id')))->on_hand->toBe(5)->reserved->toBe(0);
        expect(VendorLedgerEntry::query()->orderBy('id')->pluck('amount_cents')->all())->toBe([12400, -12400]);
        expect(AdminAlert::query()->count())->toBe(0);
        Mail::assertNothingOutgoing();
    })->with([
        'by the shopper' => [fn (Order $order) => cancelByShopper($order), OrderActorType::Customer],
        'by the seller' => [
            function (Order $order): TestResponse {
                actingAsSellerOf($order->store);

                return test()->postJson("/api/vendor/orders/{$order->number}/cancel");
            },
            OrderActorType::Vendor,
        ],
    ]);

    it('changes nothing when the job runs again', function () {
        $order = orderWithoutPayment();
        expectNoRefundRequest();
        cancelByShopper($order)->assertOk();
        $refunded = $order->fresh()->getAttributes();
        $historyCount = OrderStatusChange::query()->count();
        $this->travel(1)->hours();

        (new RefundOrder($order->fresh()))->handle(app(StripeGateway::class));

        expect($order->fresh()->getAttributes())->toBe($refunded)
            ->and(OrderStatusChange::query()->count())->toBe($historyCount);
    });

    it('still refunds a real purchase in the demo store through Stripe', function () {
        $order = reservedOrder(['store_id' => Store::factory()->sellable()->state(['is_demo' => true])]);
        deliverPaidSession($order);
        whenStripeIsAskedToRefund(fn (): string => 're_ours');

        cancelByShopper($order->refresh())->assertOk();

        expect($order->fresh())
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->stripe_refund_id->toBe('re_ours')
            ->refunded_at->toBeNull();
    });

    it('never marks another store\'s order without a payment id refunded, so it keeps failing and alerts', function () {
        config(['queue.default' => 'database']);
        $order = orderWithoutPayment(isDemoStore: false);
        expectNoRefundRequest();
        cancelByShopper($order)->assertOk();

        // The queue also holds the refresh of the store's pages, so it takes more runs than the 5 tries.
        for ($run = 1; $run <= 10 && DB::table('jobs')->exists(); $run++) {
            $this->artisan('queue:work', ['--once' => true]);
            $this->travel(3)->minutes();
        }

        expect($order->fresh())
            ->payment_status->toBe(PaymentStatus::RefundPending)
            ->refunded_at->toBeNull();
        expect(DB::table('failed_jobs')->count())->toBe(1)
            ->and(AdminAlert::query()->sole()->type)->toBe(AdminAlertType::RefundFailed);
    });
});
