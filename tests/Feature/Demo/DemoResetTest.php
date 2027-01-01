<?php

use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Catalog\Models\Category;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/DemoResetHelpers.php';

/*
 * demo:reset on a site in use (US-DEMO-03, research R17): the demo store's orders are settled with
 * Stripe before they are deleted, and a run that can't go on changes nothing.
 */

beforeEach(function () {
    prepareDemo();
    $this->store = restoreDemo();
});

describe('the unpaid orders', function () {
    it('closes every page that can still take money, and deletes all the orders', function () {
        $this->freezeSecond();
        $seeded = demoSnapshot();
        $open = orderAtOpenPage($this->store);
        $alreadyPaid = orderAtOpenPage($this->store);
        $justOver = orderAtOpenPage($this->store, ['reserved_until' => now()->subMinutes(60)]);
        $longOver = orderAtOpenPage($this->store, ['reserved_until' => now()->subMinutes(61)]);
        $stripe = fakeResetStripe(fn (ExpireSessionRequest $request) => $request->orderNumber === $alreadyPaid->number
            ? throw new CheckoutSessionCompleted($request->orderNumber)
            : null);

        $this->artisan('demo:reset')->assertSuccessful();

        expect($stripe->closedPages)->toBe([$open->stripe_checkout_session_id, $alreadyPaid->stripe_checkout_session_id, $justOver->stripe_checkout_session_id])
            ->and(Order::query()->whereKey([$open->id, $alreadyPaid->id, $justOver->id, $longOver->id])->count())->toBe(0)
            ->and(demoSnapshot())->toBe($seeded);
    });

    it('changes nothing when Stripe does not answer, and resets on the next run', function () {
        fakeResetStripe(fn () => throw new PaymentProviderUnavailable);
        $order = orderAtOpenPage($this->store);
        $before = demoSnapshot();
        Log::spy();

        $this->artisan('demo:reset')->assertFailed();

        expect(demoSnapshot())->toBe($before);
        Log::shouldHaveReceived('error')->once();

        fakeResetStripe();
        $this->artisan('demo:reset')->assertSuccessful();
        expect(Order::query()->find($order->id))->toBeNull();
    });
});

describe('a refund that still waits', function () {
    it('is asked for with the key of the refund job before the order is deleted', function () {
        $stripe = fakeResetStripe();
        $order = demoOrderAwaitingRefund($this->store);

        $this->artisan('demo:reset')->assertSuccessful();

        expect(array_column($stripe->refunds, 'idempotencyKey'))->toBe(["refund-order-{$order->id}"])
            ->and($stripe->refunds[0]->paymentIntentId)->toBe($order->stripe_payment_intent_id)
            ->and(Order::query()->find($order->id))->toBeNull();
    });

    it('is logged with the order number when Stripe refuses it, and does not stop the reset', function () {
        fakeResetStripe(whenRefunding: fn () => throw new PaymentProviderUnavailable);
        $order = demoOrderAwaitingRefund($this->store);
        Log::spy();

        $this->artisan('demo:reset')->assertSuccessful();

        expect(Order::query()->find($order->id))->toBeNull();
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message): bool => str_contains($message, $order->number));
    });
});

it('finishes the waiting Stripe events of the orders it deletes, without an alert', function () {
    // prepareDemo() fakes the queue, and a fake queue gives a worker no jobs.
    app()->forgetInstance('queue');
    Queue::clearResolvedInstance();
    config(['queue.default' => 'database']);
    fakeResetStripe(fn (ExpireSessionRequest $request) => throw new CheckoutSessionCompleted($request->orderNumber));
    $outcomes = ['its job still queued' => null, 'its tries used up' => PaymentEventOutcome::Failed, 'already processed' => PaymentEventOutcome::Processed];
    $events = [];

    foreach ($outcomes as $name => $outcome) {
        $events[$name] = deliverPaidSession(orderAtOpenPage($this->store), "evt_{$name}", ['payment_intent' => "pi_{$name}"]);
        $events[$name]->forceFill(['outcome' => $outcome, 'processed_at' => $outcome === PaymentEventOutcome::Processed ? now() : null])->save();
    }

    $this->artisan('demo:reset')->assertSuccessful();
    // The three events' own jobs, queued first.
    foreach ($outcomes as $outcome) {
        $this->artisan('queue:work', ['--once' => true]);
    }

    expect(array_map(fn (PaymentEvent $event): array => [$event->fresh()->outcome, $event->fresh()->order_id], $events))->toBe([
        'its job still queued' => [PaymentEventOutcome::Ignored, null],
        'its tries used up' => [PaymentEventOutcome::Ignored, null],
        'already processed' => [PaymentEventOutcome::Processed, null],
    ])
        ->and(DB::table('jobs')->where('payload', 'like', '%ProcessPaymentEvent%')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(AdminAlert::query()->count())->toBe(0);
});

describe('a run that does not start', function () {
    it('stops before any Stripe call when a category is missing', function () {
        $stripe = fakeResetStripe();
        orderAtOpenPage($this->store);
        Category::query()->where('slug', 'teaware')->update(['slug' => 'teaware-renamed']);
        $before = demoSnapshot();

        $this->artisan('demo:reset')->expectsOutputToContain('teaware')->assertFailed();

        expect($stripe->closedPages)->toBe([])
            ->and(demoSnapshot())->toBe($before);
    });

    it('refuses while the demo is switched off', function () {
        config(['commerce.demo.enabled' => false]);
        $stripe = fakeResetStripe();
        orderAtOpenPage($this->store);
        $before = demoSnapshot();

        $this->artisan('demo:reset')->expectsOutputToContain('switched off')->assertFailed();

        expect($stripe->closedPages)->toBe([])
            ->and(demoSnapshot())->toBe($before);
    });

    it('refuses while another run is under way', function () {
        $second = [];
        fakeResetStripe(function () use (&$second): void {
            $second = [Artisan::call('demo:reset'), Artisan::output()];
        });
        orderAtOpenPage($this->store);

        expect(Artisan::call('demo:reset'))->toBe(0);

        [$exitCode, $output] = $second;
        expect($exitCode)->toBe(1)
            ->and($output)->toContain('Another reset of the demo is running.');
    });
});
