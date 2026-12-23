<?php

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\ProcessPaymentEvent;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Jobs\ExpireSuspendedStoreOrder;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Stripe\Exception\UnexpectedValueException;

/*
 * After a suspension, ExpireSuspendedStoreOrder closes an unpaid order's payment page and then ends
 * the order (US6 AC4). Only StripeGateway is mocked.
 */

/**
 * Runs one try of the job: what it throws, the queue would try again.
 */
function runExpiryJob(Order $order): void
{
    app()->call([new ExpireSuspendedStoreOrder($order), 'handle']);
}

describe('US6 AC4 the job of one unpaid order', function () {
    it('is queued once per unpaid order of the store, after the suspension is committed', function () {
        Queue::fake([ExpireSuspendedStoreOrder::class]);
        $store = Store::factory()->sellable()->create();
        $unpaid = reservedOrder(['store_id' => $store->id]);
        Order::factory()->paid()->create(['store_id' => $store->id]);
        Order::factory()->expired()->create(['store_id' => $store->id]);
        reservedOrder();

        DB::transaction(function () use ($store): void {
            suspendStore($store);
            Queue::assertNothingPushed();
        });

        Queue::assertPushed(ExpireSuspendedStoreOrder::class, 1);
        Queue::assertPushed(ExpireSuspendedStoreOrder::class, fn (ExpireSuspendedStoreOrder $job): bool => $job->order->is($unpaid));
    });

    it('is queued with 5 tries and the waits of a refund request', function () {
        config(['queue.default' => 'database']);

        ExpireSuspendedStoreOrder::dispatch(Order::factory()->create());

        $payload = json_decode(DB::table('jobs')->sole()->payload, true);
        expect($payload['maxTries'])->toBe(5)
            ->and($payload['backoff'])->toBe('10,30,60,120');
    });

    it('closes the page outside a transaction, then ends the order and frees its stock', function () {
        $order = reservedOrder();
        // RefreshDatabase wraps the test in a transaction, so "outside" is the level seen here.
        $outsideLevel = DB::transactionLevel();
        $seen = [];
        recordClosedPages(function () use ($order, &$seen): void {
            $seen = [$order->fresh()->status, DB::transactionLevel()];
        });

        runExpiryJob($order);

        expect($seen)->toBe([OrderStatus::PendingPayment, $outsideLevel])
            ->and($order->fresh()->status)->toBe(OrderStatus::Expired)
            ->and(ProductVariant::query()->find($order->items()->value('variant_id'))->reserved)->toBe(0);
        expect(OrderStatusChange::query()->sole())
            ->reason->toBe(OrderStatusReason::StoreSuspended)
            ->actor_type->toBe(OrderActorType::System);
    });

    it('leaves an order that was paid or cancelled meanwhile as it is, and is not tried again', function (Closure $meanwhile, Closure $stripeAnswer) {
        $order = reservedOrder();
        $meanwhile($order);
        $settled = $order->fresh()->getAttributes();
        $movementCount = InventoryMovement::query()->count();
        recordClosedPages($stripeAnswer);

        runExpiryJob($order);

        expect($order->fresh()->getAttributes())->toBe($settled)
            ->and(InventoryMovement::query()->count())->toBe($movementCount);
    })->with([
        'the webhook confirmed it' => [
            fn (Order $order) => ProcessPaymentEvent::dispatchSync(PaymentEvent::factory()->checkoutCompleted($order)->create()),
            fn () => null,
        ],
        'paid on the page, the webhook not here yet' => [
            fn () => null,
            fn (ExpireSessionRequest $request) => throw new CheckoutSessionCompleted($request->orderNumber),
        ],
        'cancelled for a wrong amount' => [
            function (Order $order): void {
                Queue::fake([RefundOrder::class]);
                deliverPaidSession($order, sessionChanges: ['amount_total' => 1]);
            },
            fn () => null,
        ],
    ]);

    it('throws while Stripe is down, so it is tried again, and ends the order once Stripe answers', function (Throwable $outage) {
        $order = reservedOrder();
        $isStripeDown = true;
        recordClosedPages(function () use (&$isStripeDown, $outage): void {
            if ($isStripeDown) {
                throw $outage;
            }
        });

        expect(fn () => runExpiryJob($order))->toThrow($outage::class);
        expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
        $isStripeDown = false;
        runExpiryJob($order);

        expect($order->fresh()->status)->toBe(OrderStatus::Expired);
    })->with([
        'no answer, or an error' => [new PaymentProviderUnavailable],
        'an answer that is not JSON, which the gateway lets through' => [new UnexpectedValueException('Invalid response body from API')],
    ]);

    it('fails at once, without another try, when the order is refused for an unforeseen reason', function () {
        $order = reservedOrder();
        $refusal = new ApiException(ErrorCode::NotFound, 'An unforeseen refusal.');
        recordClosedPages(fn () => throw $refusal);
        $job = (new ExpireSuspendedStoreOrder($order))->withFakeQueueInteractions();

        app()->call([$job, 'handle']);

        $job->assertFailedWith($refusal)->assertNotReleased();
        expect($order->fresh()->status)->toBe(OrderStatus::PendingPayment);
    });

    it('still closes the page and ends the order when the store was reactivated meanwhile', function () {
        Queue::fake([ExpireSuspendedStoreOrder::class]);
        $order = reservedOrder();
        suspendStore($order->store);
        app(ChangeStoreStatus::class)->handle($order->store->refresh(), StoreStatus::Active, StoreActorType::System);
        $closedPages = recordClosedPages();

        runExpiryJob($order);

        expect($closedPages->getArrayCopy())->toBe([$order->stripe_checkout_session_id])
            ->and($order->fresh()->status)->toBe(OrderStatus::Expired)
            ->and(OrderStatusChange::query()->sole()->reason)->toBe(OrderStatusReason::StoreSuspended);
    });
});

describe('US6 AC4 the expired event that closing the page sends', function () {
    it('ends the order as STORE_SUSPENDED when it arrives before the job, which then changes nothing', function () {
        Queue::fake([ExpireSuspendedStoreOrder::class]);
        $order = reservedOrder();
        suspendStore($order->store);

        deliverSessionEvent($order, 'checkout.session.expired');
        $ended = $order->fresh()->getAttributes();
        $closedPages = recordClosedPages();
        runExpiryJob($order);

        expect($order->fresh()->getAttributes())->toBe($ended)
            ->and($closedPages->getArrayCopy())->toBe([]);
        expect(OrderStatusChange::query()->sole())
            ->to_value->toBe('expired')
            ->reason->toBe(OrderStatusReason::StoreSuspended);
    });
});
