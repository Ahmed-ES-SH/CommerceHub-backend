<?php

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Data\RefundRequest;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Str;
use Mockery\MockInterface;

require_once __DIR__.'/RestoreDemoHelpers.php';

/**
 * A Stripe double that records the pages the reset closes and the refunds it asks for. The closures can
 * answer differently, or do what a shopper does in the meantime.
 *
 * @param  (Closure(ExpireSessionRequest): void)|null  $whenClosing
 * @param  (Closure(RefundRequest): void)|null  $whenRefunding
 */
function fakeResetStripe(?Closure $whenClosing = null, ?Closure $whenRefunding = null): object
{
    $calls = new class
    {
        /** @var list<string> session ids */
        public array $closedPages = [];

        /** @var list<RefundRequest> */
        public array $refunds = [];
    };

    // Partial, so that the signed webhooks of the tests are still verified.
    test()->partialMock(StripeGateway::class, function (MockInterface $stripe) use ($calls, $whenClosing, $whenRefunding): void {
        $stripe->shouldReceive('expireCheckoutSession')->andReturnUsing(function (ExpireSessionRequest $request) use ($calls, $whenClosing): void {
            $calls->closedPages[] = $request->checkoutSessionId;
            $whenClosing?->__invoke($request);
        });
        $stripe->shouldReceive('createRefund')->andReturnUsing(function (RefundRequest $request) use ($calls, $whenRefunding): string {
            $calls->refunds[] = $request;
            $whenRefunding?->__invoke($request);

            return "re_{$request->orderId}";
        });
    });

    return $calls;
}

/**
 * A shopper's order of the store that still waits for payment on an open page.
 *
 * @param  array<string, mixed>  $attributes
 */
function orderAtOpenPage(Store $store, array $attributes = []): Order
{
    return Order::factory()->pendingPayment()->create([
        'store_id' => $store->id,
        'stripe_checkout_session_id' => 'cs_test_'.Str::random(12),
        ...$attributes,
    ]);
}

/**
 * A cancelled order whose payment still waits for its refund request.
 */
function demoOrderAwaitingRefund(Store $store): Order
{
    return Order::factory()->create([
        'store_id' => $store->id,
        'status' => 'cancelled',
        'payment_status' => 'refund_pending',
        'paid_at' => now(),
        'stripe_payment_intent_id' => 'pi_test_'.Str::random(12),
    ]);
}
