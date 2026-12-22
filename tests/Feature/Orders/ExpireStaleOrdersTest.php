<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\StripeGateway;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Mockery\MockInterface;

/*
 * `orders:expire-stale` (FR-027, FR-IN-2): the safety net for pending orders whose Stripe webhook
 * never arrived.
 */

/**
 * Records which payment pages Stripe is asked to close, in order; the closure can answer differently.
 *
 * @param  (Closure(ExpireSessionRequest): void)|null  $answer
 * @return ArrayObject<int, string> session ids
 */
function recordClosedPages(?Closure $answer = null): ArrayObject
{
    $sessionIds = new ArrayObject;

    test()->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('expireCheckoutSession')
        ->andReturnUsing(function (ExpireSessionRequest $request) use ($sessionIds, $answer): void {
            $sessionIds->append($request->checkoutSessionId);
            $answer?->__invoke($request);
        }));

    return $sessionIds;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function staleOrder(string $sessionId, int $minutesPastTime = 10, array $attributes = []): Order
{
    return reservedOrder(['stripe_checkout_session_id' => $sessionId, 'reserved_until' => now()->subMinutes($minutesPastTime), ...$attributes]);
}

describe('FR-027 orders:expire-stale', function () {
    it('ends orders from 5 minutes past their time and releases their stock', function () {
        $this->freezeSecond();
        $due = staleOrder('cs_due', attributes: ['reserved_until' => now()->subMinutes(5)]);
        $notDue = staleOrder('cs_not_due', attributes: ['reserved_until' => now()->subMinutes(5)->addSecond()]);
        $closedPages = recordClosedPages();

        $this->artisan('orders:expire-stale')->assertSuccessful();

        expect($closedPages->getArrayCopy())->toBe(['cs_due'])
            ->and($due->fresh()->status)->toBe(OrderStatus::Expired)
            ->and(ProductVariant::query()->find($due->items()->value('variant_id'))->reserved)->toBe(0)
            ->and($notDue->fresh()->status)->toBe(OrderStatus::PendingPayment);
        expect(OrderStatusChange::query()->sole())
            ->reason->toBe(OrderStatusReason::SessionExpired)
            ->actor_type->toBe(OrderActorType::System);
    });

    it('takes the oldest waiting orders first, up to the limit of one run', function () {
        config(['commerce.stale_order_batch_size' => 2]);
        staleOrder('cs_newest', 10);
        staleOrder('cs_oldest', 30);
        staleOrder('cs_middle', 20);
        Order::factory()->expired()->create(['reserved_until' => now()->subMinutes(40)]);
        $closedPages = recordClosedPages();

        $this->artisan('orders:expire-stale')->assertSuccessful();

        expect($closedPages->getArrayCopy())->toBe(['cs_oldest', 'cs_middle']);
    });

    it('reports an order that fails and still ends the others', function () {
        Exceptions::fake();
        $first = staleOrder('cs_first', 30);
        $failing = staleOrder('cs_failing', 20);
        $last = staleOrder('cs_last', 10);
        recordClosedPages(function (ExpireSessionRequest $request): void {
            if ($request->checkoutSessionId === 'cs_failing') {
                throw new PaymentProviderUnavailable;
            }
        });

        $this->artisan('orders:expire-stale')->assertSuccessful();

        Exceptions::assertReported(PaymentProviderUnavailable::class);
        expect($first->fresh()->status)->toBe(OrderStatus::Expired)
            ->and($failing->fresh()->status)->toBe(OrderStatus::PendingPayment)
            ->and($last->fresh()->status)->toBe(OrderStatus::Expired);
    });

    it('does not call Stripe for an order that was paid after the run started', function () {
        staleOrder('cs_first', 30);
        $paidMeanwhile = staleOrder('cs_paid_meanwhile', 20);
        $closedPages = recordClosedPages(fn () => ProcessPaymentEvent::dispatchSync(PaymentEvent::factory()->checkoutCompleted($paidMeanwhile)->create()));

        $this->artisan('orders:expire-stale')->assertSuccessful();

        expect($closedPages->getArrayCopy())->toBe(['cs_first'])
            ->and($paidMeanwhile->fresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(AdminAlert::query()->count())->toBe(0);
    });
});

describe('a completed payment page', function () {
    it('leaves the waiting order alone and raises one alert, however often it runs', function () {
        $order = staleOrder('cs_completed');
        recordClosedPages(fn (ExpireSessionRequest $request) => throw new CheckoutSessionCompleted($request->orderNumber));
        Log::spy();

        $this->artisan('orders:expire-stale')->assertSuccessful();
        $this->artisan('orders:expire-stale')->assertSuccessful();

        expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment)
            ->and(ProductVariant::query()->find($order->items()->value('variant_id'))->reserved)->toBe(2);
        expect(AdminAlert::query()->sole())
            ->type->toBe(AdminAlertType::WebhookProcessingFailed)
            ->order_id->toBe($order->id);
        Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context): bool => $context['order_id'] === $order->id);
    });

    it('raises no alert when the webhook confirms the order in the meantime', function () {
        $order = staleOrder('cs_completed');
        recordClosedPages(function (ExpireSessionRequest $request) use ($order): void {
            ProcessPaymentEvent::dispatchSync(PaymentEvent::factory()->checkoutCompleted($order)->create());

            throw new CheckoutSessionCompleted($request->orderNumber);
        });

        $this->artisan('orders:expire-stale')->assertSuccessful();

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed)
            ->and(AdminAlert::query()->count())->toBe(0);
    });
});
