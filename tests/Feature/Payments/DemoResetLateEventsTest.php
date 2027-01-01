<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

/*
 * Stripe events that arrive after the demo reset has deleted their order (research R17). The payment pages
 * and refunds of such orders carry a mark, and only a marked event may find no order without anyone
 * hearing of it.
 */

// The event type, the session's payment status or the refund's status, and the alerts it raises unmarked.
dataset('late events', [
    'session completed, paid' => ['checkout.session.completed', 'paid', 1],
    'async payment succeeded' => ['checkout.session.async_payment_succeeded', 'paid', 1],
    'async payment failed' => ['checkout.session.async_payment_failed', 'unpaid', 0],
    'session expired' => ['checkout.session.expired', 'unpaid', 0],
    'refund created' => ['refund.created', 'pending', 0],
    'refund updated' => ['refund.updated', 'succeeded', 0],
    'refund failed' => ['refund.failed', 'failed', 0],
]);

/**
 * Delivers an event of the order's payment page or refund, marked unless said otherwise.
 *
 * @param  string  $status  the session's payment status, or the refund's status
 */
function deliverEventAbout(Order $order, string $type, string $status, bool $isMarked = true): PaymentEvent
{
    $object = str_starts_with($type, 'refund.')
        ? ['id' => 're_ours', 'object' => 'refund', 'amount' => 12900, 'status' => $status, 'failure_reason' => null]
        : ['id' => $order->stripe_checkout_session_id, 'object' => 'checkout.session', 'amount_total' => 12900, 'payment_status' => $status];
    $mark = $isMarked ? ['demo_reset' => '1'] : [];

    return deliverStripeEvent($type, 'evt_late_1', [
        ...$object,
        'currency' => 'usd',
        'payment_intent' => 'pi_test_1',
        'metadata' => ['order_id' => (string) $order->id, ...$mark],
    ]);
}

function deletedOrder(): Order
{
    $order = reservedOrder();
    $order->delete();

    return $order;
}

function expectIgnoredAsExpected(PaymentEvent $event): void
{
    expect($event->fresh()->outcome)->toBe(PaymentEventOutcome::Ignored)
        ->and(AdminAlert::query()->count())->toBe(0);
    Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $context['payment_event_id'] === $event->id);
    Log::shouldNotHaveReceived('error');
}

describe('an event about an order that is gone', function () {
    it('is ignored as expected when it carries the mark', function (string $type, string $status) {
        $order = deletedOrder();
        Log::spy();

        $event = deliverEventAbout($order, $type, $status);

        expectIgnoredAsExpected($event);
    })->with('late events');

    it('is still logged as an error without the mark, and alerts when it reports a payment', function (
        string $type,
        string $status,
        int $alertCount,
    ) {
        $order = deletedOrder();
        Log::spy();

        $event = deliverEventAbout($order, $type, $status, isMarked: false);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored)
            ->and(AdminAlert::query()->where('type', AdminAlertType::WebhookProcessingFailed)->count())
            ->toBe($alertCount);
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'Ignored') && $context['payment_event_id'] === $event->id);
    })->with('late events');

    it('is ignored as expected when its order was deleted while it waited in the queue', function (string $type, string $status) {
        config(['queue.default' => 'database']);
        $order = reservedOrder();
        $event = deliverEventAbout($order, $type, $status);
        expect($event->order_id)->toBe($order->id);
        $order->delete();
        Log::spy();

        $this->artisan('queue:work', ['--once' => true]);

        expect($event->fresh()->order_id)->toBeNull();
        expectIgnoredAsExpected($event);
    })->with([
        'a payment' => ['checkout.session.completed', 'paid'],
        'a refund' => ['refund.updated', 'succeeded'],
    ]);

    it('is ignored as expected when payments:reconcile sends it again', function () {
        config(['queue.default' => 'database']);
        $order = reservedOrder();
        $event = deliverEventAbout($order, 'checkout.session.completed', 'paid');
        // Its job failed until the tries ran out, and then the order was deleted.
        DB::table('jobs')->delete();
        DB::table('payment_events')->where('id', $event->id)
            ->update(['outcome' => PaymentEventOutcome::Failed, 'received_at' => now()->subHour()]);
        $order->delete();
        Log::spy();

        $this->artisan('payments:reconcile')->assertSuccessful();
        $this->artisan('queue:work', ['--once' => true]);

        expectIgnoredAsExpected($event);
    });
});

describe('an event whose order is deleted between the lookup and the insert', function () {
    beforeEach(function () {
        // Outside the test's transaction, as a webhook request is, where a refused insert aborts nothing
        // else. Laravel rebuilds the database after a test that ends this way.
        DB::rollBack();
        $this->order = reservedOrder();
        // As the demo reset can: the webhook has found the order, and its insert comes too late.
        Order::retrieved(fn (Order $found) => DB::table('orders')->where('id', $found->id)->delete());
        Log::spy();
    });

    it('is stored without the order and ignored as expected when it carries the mark', function () {
        $event = deliverEventAbout($this->order, 'checkout.session.completed', 'paid');

        expect($event)->order_id->toBeNull()->store_id->toBeNull();
        expectIgnoredAsExpected($event);
    });

    it('still alerts about a payment without the mark', function () {
        $event = deliverEventAbout($this->order, 'checkout.session.completed', 'paid', isMarked: false);

        expect($event)->order_id->toBeNull()->outcome->toBe(PaymentEventOutcome::Ignored)
            ->and(AdminAlert::query()->sole()->type)->toBe(AdminAlertType::WebhookProcessingFailed);
    });
});

describe('a marked event whose order still exists', function () {
    it('moves the order as any event does', function (
        Closure $makeOrder,
        string $type,
        string $status,
        OrderStatus $orderStatus,
        PaymentStatus $paymentStatus,
    ) {
        $order = $makeOrder();

        $event = deliverEventAbout($order, $type, $status);

        expect($event->outcome)->toBe(PaymentEventOutcome::Processed)
            ->and($order->fresh())
            ->status->toBe($orderStatus)
            ->payment_status->toBe($paymentStatus);
    })->with([
        'a payment confirms it' => [fn () => reservedOrder(), 'checkout.session.completed', 'paid', OrderStatus::Confirmed, PaymentStatus::Paid],
        'an expired page ends it' => [fn () => reservedOrder(), 'checkout.session.expired', 'unpaid', OrderStatus::Expired, PaymentStatus::Unpaid],
        'a refund settles it' => [
            function (): Order {
                Queue::fake([RefundOrder::class]);
                $order = paidOrder();

                return app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $order->user_id);
            },
            'refund.updated', 'succeeded', OrderStatus::Cancelled, PaymentStatus::Refunded,
        ],
    ]);

    it('still alerts about a payment on another page than the order\'s own', function () {
        $order = reservedOrder();

        $event = deliverPaidSession($order, sessionChanges: [
            'id' => 'cs_test_other',
            'metadata' => ['order_id' => (string) $order->id, 'demo_reset' => '1'],
        ]);

        expect($event->outcome)->toBe(PaymentEventOutcome::Ignored);
        expect(AdminAlert::query()->sole())
            ->type->toBe(AdminAlertType::WebhookProcessingFailed)
            ->order_id->toBe($order->id);
    });
});
