<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Exceptions\PaymentEventNotApplicable;
use App\Domain\Payments\Handlers\PaymentEventHandler;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

/*
 * Event processing (research R7/R8, NFR-OPS-1): route by type, record the outcome, never loop on
 * a state mismatch, and alert once when retries run out.
 */

/**
 * Registers a handler for `checkout.session.completed` that runs the given closure.
 *
 * @param  Closure(PaymentEvent): void  $handle
 */
function handleCheckoutCompletedWith(Closure $handle): void
{
    app()->instance('tests.checkout-completed-handler', new class($handle) implements PaymentEventHandler
    {
        public function __construct(private Closure $handle) {}

        public function handle(PaymentEvent $paymentEvent): void
        {
            ($this->handle)($paymentEvent);
        }
    });

    config(['commerce.webhook_handlers' => ['checkout.session.completed' => 'tests.checkout-completed-handler']]);
}

function checkoutCompletedPaymentEvent(?Order $order = null): PaymentEvent
{
    return PaymentEvent::factory()->checkoutCompleted($order ?? Order::factory()->create())->create();
}

describe('NFR-OPS-1 ProcessPaymentEvent', function () {
    it('runs the handler registered for the event type and records it as processed', function () {
        $handledEventIds = [];
        handleCheckoutCompletedWith(function (PaymentEvent $paymentEvent) use (&$handledEventIds) {
            $handledEventIds[] = $paymentEvent->id;
        });
        $paymentEvent = checkoutCompletedPaymentEvent();

        ProcessPaymentEvent::dispatchSync($paymentEvent);

        expect($handledEventIds)->toBe([$paymentEvent->id])
            ->and($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Processed)
            ->processed_at->not->toBeNull()
            ->attempts->toBe(1)
            ->error->toBeNull();
    });

    it('ignores an event type that has no handler', function () {
        config(['commerce.webhook_handlers' => []]);
        $paymentEvent = checkoutCompletedPaymentEvent();

        ProcessPaymentEvent::dispatchSync($paymentEvent);

        expect($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Ignored)
            ->processed_at->not->toBeNull();
    });

    it('does not run the handler again for an event that is already processed', function () {
        $runs = 0;
        handleCheckoutCompletedWith(function () use (&$runs) {
            $runs++;
        });
        $paymentEvent = checkoutCompletedPaymentEvent();

        ProcessPaymentEvent::dispatchSync($paymentEvent);
        ProcessPaymentEvent::dispatchSync($paymentEvent->fresh());

        expect($runs)->toBe(1);
    });

    it('does not run the handler for a duplicate job whose event was processed after it was queued', function () {
        $runs = 0;
        handleCheckoutCompletedWith(function () use (&$runs) {
            $runs++;
        });
        $paymentEvent = checkoutCompletedPaymentEvent();
        $duplicateJob = new ProcessPaymentEvent(PaymentEvent::query()->findOrFail($paymentEvent->id));

        ProcessPaymentEvent::dispatchSync($paymentEvent);
        $duplicateJob->handle();

        expect($runs)->toBe(1)
            ->and($paymentEvent->fresh()->outcome)->toBe(PaymentEventOutcome::Processed);
    });

    it('ignores a handler state mismatch, rolls its writes back and logs it without retrying', function () {
        Log::spy();
        handleCheckoutCompletedWith(function (PaymentEvent $paymentEvent) {
            DB::table('orders')->where('id', $paymentEvent->order_id)->update(['stripe_charge_id' => 'ch_written_before_the_mismatch']);

            throw new PaymentEventNotApplicable('Order is no longer pending payment.');
        });
        $paymentEvent = checkoutCompletedPaymentEvent();

        ProcessPaymentEvent::dispatchSync($paymentEvent);

        expect($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Ignored)
            ->error->toBe('Order is no longer pending payment.')
            ->and(Order::query()->find($paymentEvent->order_id)->stripe_charge_id)->toBeNull();
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'Ignored') && $context['payment_event_id'] === $paymentEvent->id)->once();
    });

    it('ignores an illegal order transition rejected by orders_status_transition_guard', function () {
        Log::spy();
        handleCheckoutCompletedWith(function (PaymentEvent $paymentEvent) {
            DB::table('orders')->where('id', $paymentEvent->order_id)->update(['status' => 'expired', 'payment_status' => 'refund_pending']);
        });
        $paymentEvent = checkoutCompletedPaymentEvent(Order::factory()->paid()->create());

        ProcessPaymentEvent::dispatchSync($paymentEvent);

        expect($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Ignored)
            ->error->toContain('illegal order status transition confirmed -> expired');
        Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context): bool => str_starts_with($message, 'Ignored') && $context['payment_event_id'] === $paymentEvent->id)->once();
    });

    it('rethrows an unexpected error so the queue retries it', function () {
        handleCheckoutCompletedWith(function () {
            throw new RuntimeException('Stripe timed out.');
        });
        $paymentEvent = checkoutCompletedPaymentEvent();

        expect(fn () => (new ProcessPaymentEvent($paymentEvent))->handle())
            ->toThrow(RuntimeException::class, 'Stripe timed out.')
            ->and($paymentEvent->fresh())
            ->outcome->toBeNull()
            ->attempts->toBe(1);
    });

    it('is queued with 5 tries and a backoff', function () {
        config(['queue.default' => 'database']);

        ProcessPaymentEvent::dispatch(checkoutCompletedPaymentEvent());

        $payload = json_decode(DB::table('jobs')->sole()->payload, true);
        expect($payload['maxTries'])->toBe(5)
            ->and($payload['backoff'])->not->toBeNull();
    });

    it('records the failure without secrets and raises one alert once retries run out', function () {
        $paymentEvent = checkoutCompletedPaymentEvent();
        $error = new RuntimeException('Invalid API key provided: sk_test_abc123DEF456');

        (new ProcessPaymentEvent($paymentEvent))->failed($error);
        (new ProcessPaymentEvent($paymentEvent))->failed($error);

        expect($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Failed)
            ->error->toBe('Invalid API key provided: [redacted]');
        expect(AdminAlert::query()->sole())
            ->type->toBe(AdminAlertType::WebhookProcessingFailed)
            ->order_id->toBe($paymentEvent->order_id)
            ->payment_event_id->toBe($paymentEvent->id)
            ->message->not->toContain('sk_test_');
    });

    it('raises no second alert when an event without an order keeps failing', function () {
        $paymentEvent = PaymentEvent::factory()->create();

        (new ProcessPaymentEvent($paymentEvent))->failed(new RuntimeException('First run.'));
        (new ProcessPaymentEvent($paymentEvent->fresh()))->failed(new RuntimeException('Later run.'));

        expect(AdminAlert::query()->count())->toBe(1)
            ->and($paymentEvent->fresh()->error)->toBe('Later run.');
    });

    it('runs a failed event again and clears its error', function () {
        handleCheckoutCompletedWith(fn () => null);
        $paymentEvent = PaymentEvent::factory()->checkoutCompleted(Order::factory()->create())
            ->create(['outcome' => PaymentEventOutcome::Failed, 'error' => 'Connection lost.']);

        ProcessPaymentEvent::dispatchSync($paymentEvent);

        expect($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Processed)
            ->processed_at->not->toBeNull()
            ->error->toBeNull();
    });
});

describe('an event that another try finished first', function () {
    it('is not overwritten by a late failure', function () {
        handleCheckoutCompletedWith(fn () => null);
        $paymentEvent = checkoutCompletedPaymentEvent();
        $lateTry = new ProcessPaymentEvent(PaymentEvent::query()->findOrFail($paymentEvent->id));
        ProcessPaymentEvent::dispatchSync($paymentEvent);

        $lateTry->failed(new RuntimeException('Timed out.'));

        expect($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Processed)
            ->error->toBeNull()
            ->and(AdminAlert::query()->count())->toBe(0);
    });

    it('is not overwritten when this try finds that it no longer fits the order', function () {
        handleCheckoutCompletedWith(fn () => throw new PaymentEventNotApplicable('Order is no longer pending payment.'));
        $paymentEvent = checkoutCompletedPaymentEvent();
        // The other try finishes between this handler's rollback and the recording of its outcome.
        Event::listen(TransactionRolledBack::class, fn () => PaymentEvent::query()
            ->whereKey($paymentEvent->id)
            ->update(['outcome' => PaymentEventOutcome::Processed, 'processed_at' => now()]));

        ProcessPaymentEvent::dispatchSync($paymentEvent);

        expect($paymentEvent->fresh())
            ->outcome->toBe(PaymentEventOutcome::Processed)
            ->error->toBeNull()
            ->and(AdminAlert::query()->count())->toBe(0);
    });
});
