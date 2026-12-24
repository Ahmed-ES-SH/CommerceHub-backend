<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\ResendMissingRefunds;
use App\Domain\Payments\Actions\RetryUnfinishedPaymentEvents;
use App\Domain\Payments\Data\RefundRequest;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\StripeGateway;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

/*
 * `payments:reconcile` (US-CHK-05): the safety net for payment events and refund requests whose queued job
 * was lost or kept failing.
 */

/**
 * @param  array<string, mixed>  $attributes
 */
function orderWithoutRefundRequest(array $attributes = []): Order
{
    return Order::factory()->expired()->create([
        'payment_status' => PaymentStatus::RefundPending,
        'paid_at' => now()->subHour(),
        'refund_requested_at' => now()->subHour(),
        'stripe_payment_intent_id' => fake()->unique()->regexify('pi_[a-z0-9]{16}'),
        ...$attributes,
    ]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function alertAbout(Order $order, array $attributes = []): AdminAlert
{
    return AdminAlert::factory()->create(['type' => AdminAlertType::RefundFailed, 'order_id' => $order->id, ...$attributes]);
}

/**
 * The times around the two ends of the window, with whether they belong to it.
 *
 * @return array<string, array{Closure(): DateTimeInterface, bool}>
 */
function reconcileWindowEdges(): array
{
    return [
        'one second too new' => [fn () => now()->subMinutes(10)->addSecond(), false],
        '10 minutes old' => [fn () => now()->subMinutes(10), true],
        '3 days old' => [fn () => now()->subDays(3), true],
        'one second too old' => [fn () => now()->subDays(3)->subSecond(), false],
    ];
}

describe('unfinished payment events', function () {
    it('queues events again that never finished or failed, whatever the order\'s state', function () {
        Queue::fake([ProcessPaymentEvent::class]);
        $received = ['received_at' => now()->subHour()];
        $unfinished = PaymentEvent::factory()->checkoutCompleted(Order::factory()->paid()->create())->create($received);
        $failed = PaymentEvent::factory()->create([...$received, 'outcome' => PaymentEventOutcome::Failed]);
        PaymentEvent::factory()->create([...$received, 'outcome' => PaymentEventOutcome::Processed, 'processed_at' => now()]);
        PaymentEvent::factory()->create([...$received, 'outcome' => PaymentEventOutcome::Ignored, 'processed_at' => now()]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        expect(Queue::pushed(ProcessPaymentEvent::class)->map(fn (ProcessPaymentEvent $job): int => $job->paymentEvent->id)->all())
            ->toBe([$unfinished->id, $failed->id]);
    });

    it('judges their age by when they were received, both ends included', function (Closure $receivedAt, bool $isInWindow) {
        $this->freezeSecond();
        Queue::fake([ProcessPaymentEvent::class]);
        // Created at a time that would give the opposite answer.
        PaymentEvent::factory()->create(['received_at' => $receivedAt(), 'stripe_created_at' => $isInWindow ? now() : now()->subHour()]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        Queue::assertPushedTimes(ProcessPaymentEvent::class, $isInWindow ? 1 : 0);
    })->with(reconcileWindowEdges());

    it('applies an event that failed before', function () {
        $order = reservedOrder();
        $event = PaymentEvent::factory()->checkoutCompleted($order)->create([
            'received_at' => now()->subHour(),
            'outcome' => PaymentEventOutcome::Failed,
            'error' => 'Connection lost.',
        ]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($event->fresh())
            ->outcome->toBe(PaymentEventOutcome::Processed)
            ->error->toBeNull();
    });

    it('reports an event that fails again, alerts only once and still applies the others', function () {
        Exceptions::fake();
        // An event whose payload has no Stripe object breaks its handler every time.
        $broken = PaymentEvent::factory()->create([
            'type' => 'refund.updated',
            'payload' => ['data' => []],
            'received_at' => now()->subHours(2),
        ]);
        $order = reservedOrder();
        PaymentEvent::factory()->checkoutCompleted($order)->create(['received_at' => now()->subHour()]);

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->artisan('payments:reconcile')->assertSuccessful();

        Exceptions::assertReported(ErrorException::class);
        expect($broken->fresh())
            ->outcome->toBe(PaymentEventOutcome::Failed)
            ->attempts->toBe(2)
            ->and($order->fresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(AdminAlert::query()->sole()->payment_event_id)->toBe($broken->id);
    });
});

describe('missing refund requests', function () {
    it('sends the refund of a late payment when the first job was lost', function () {
        Queue::fake([RefundOrder::class]);
        $order = reservedOrder();
        deliverSessionEvent($order, 'checkout.session.expired', 'evt_expired');
        deliverPaidSession($order);
        Queue::assertPushedTimes(RefundOrder::class, 1);
        $this->travel(11)->minutes();

        $this->artisan('payments:reconcile')->assertSuccessful();

        Queue::assertPushedTimes(RefundOrder::class, 2);
        expect(Queue::pushed(RefundOrder::class)->last()->order->id)->toBe($order->id);
    });

    it('leaves orders alone that have a refund or wait for none', function () {
        Queue::fake([RefundOrder::class]);
        orderWithoutRefundRequest(['stripe_refund_id' => 're_saved']);
        orderWithoutRefundRequest(['payment_status' => PaymentStatus::Refunded, 'refunded_at' => now()]);
        orderWithoutRefundRequest(['payment_status' => PaymentStatus::RefundFailed]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        Queue::assertNotPushed(RefundOrder::class);
    });

    it('asks no more once the failed refund is resolved, even with a newer alert open', function (bool $hasNewerOpenAlert) {
        Queue::fake([RefundOrder::class]);
        $resolved = orderWithoutRefundRequest();
        alertAbout($resolved, ['resolved_at' => now()]);

        if ($hasNewerOpenAlert) {
            alertAbout($resolved);
        }

        $unresolved = orderWithoutRefundRequest();

        $this->artisan('payments:reconcile')->assertSuccessful();

        expect(Queue::pushed(RefundOrder::class)->map(fn (RefundOrder $job): int => $job->order->id)->all())->toBe([$unresolved->id]);
    })->with(['resolved' => [false], 'resolved, then raised again' => [true]]);

    it('still asks when no failed refund was resolved', function (array $alert) {
        Queue::fake([RefundOrder::class]);
        alertAbout(orderWithoutRefundRequest(), $alert);

        $this->artisan('payments:reconcile')->assertSuccessful();

        Queue::assertPushedTimes(RefundOrder::class, 1);
    })->with([
        'the failed refund is open' => [[]],
        'another kind of alert is resolved' => [fn () => ['type' => AdminAlertType::AutoRefundOrderNotPayable, 'resolved_at' => now()]],
    ]);

    it('asks nothing from a try that was already queued when the alert was resolved', function () {
        Queue::fake([RefundOrder::class]);
        $order = orderWithoutRefundRequest();
        $this->artisan('payments:reconcile')->assertSuccessful();
        alertAbout($order, ['resolved_at' => now()]);
        $this->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldNotReceive('createRefund'));
        $job = Queue::pushed(RefundOrder::class)->sole();

        $job->handle(app(StripeGateway::class));
        $job->failed();

        expect(AdminAlert::query()->count())->toBe(1);
    });

    it('judges their age by when the refund was requested, both ends included', function (Closure $requestedAt, bool $isInWindow) {
        $this->freezeSecond();
        Queue::fake([RefundOrder::class]);
        // Paid at a time that would give the opposite answer.
        orderWithoutRefundRequest(['refund_requested_at' => $requestedAt(), 'paid_at' => $isInWindow ? now() : now()->subHour()]);

        $this->artisan('payments:reconcile')->assertSuccessful();

        Queue::assertPushedTimes(RefundOrder::class, $isInWindow ? 1 : 0);
    })->with(reconcileWindowEdges());

    it('reports a request that fails and still sends the others', function () {
        Exceptions::fake();
        $failing = orderWithoutRefundRequest();
        $next = orderWithoutRefundRequest();
        $this->partialMock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createRefund')->twice()
            ->andReturnUsing(fn (RefundRequest $request): string => $request->orderId === $failing->id ? throw new PaymentProviderUnavailable : 're_next'));

        $this->artisan('payments:reconcile')->assertSuccessful();

        Exceptions::assertReported(PaymentProviderUnavailable::class);
        expect($failing->fresh()->stripe_refund_id)->toBeNull()
            ->and($next->fresh()->stripe_refund_id)->toBe('re_next');
    });
});

it('runs one half when the other one breaks', function (string $brokenAction, string $sentJob) {
    Exceptions::fake();
    Queue::fake([ProcessPaymentEvent::class, RefundOrder::class]);
    PaymentEvent::factory()->create(['received_at' => now()->subHour()]);
    orderWithoutRefundRequest();
    // Neither half can break by itself without also breaking the test's database transaction.
    $this->mock($brokenAction, fn (MockInterface $action) => $action->shouldReceive('handle')->once()->andThrow(new RuntimeException('Database gone.')));

    $this->artisan('payments:reconcile')->assertSuccessful();

    Exceptions::assertReported(RuntimeException::class);
    Queue::assertPushedTimes($sentJob, 1);
})->with([
    'events break' => [RetryUnfinishedPaymentEvents::class, RefundOrder::class],
    'refunds break' => [ResendMissingRefunds::class, ProcessPaymentEvent::class],
]);
