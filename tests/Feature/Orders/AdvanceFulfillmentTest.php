<?php

use App\Domain\Orders\Actions\AdvanceFulfillment;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\Queue;

/*
 * The seller's delivery steps (US-ORD-01 AC2): forward only, one at a time, on a confirmed order.
 */

/**
 * Asks for the step as the order's seller.
 */
function moveDelivery(Order $order, FulfillmentStatus $to): Order
{
    return app(AdvanceFulfillment::class)->handle($order, $to, $order->store->owner_id);
}

function expectRefusedStep(Closure $move): void
{
    expect($move)->toThrow(fn (ApiException $exception) => expect($exception->errorCode)->toBe(ErrorCode::IllegalTransition));
}

it('moves one step at a time and records the seller and the time of each', function () {
    $this->freezeSecond();
    $order = paidOrder();
    $vendorId = $order->store->owner_id;
    $start = now();

    foreach ([FulfillmentStatus::Processing, FulfillmentStatus::Shipped, FulfillmentStatus::Delivered] as $step) {
        $this->travel(1)->hours();
        moveDelivery($order, $step);
    }

    $steps = OrderStatusChange::query()->where('order_id', $order->id)->where('actor_type', OrderActorType::Vendor)->orderBy('id')->get();
    expect($steps->pluck('to_value')->all())->toBe(['processing', 'shipped', 'delivered'])
        ->and($steps->pluck('actor_id')->all())->toBe([$vendorId, $vendorId, $vendorId])
        ->and($steps->pluck('created_at')->all())->toEqual([
            $start->copy()->addHour(), $start->copy()->addHours(2), $start->copy()->addHours(3),
        ])
        ->and($order->fresh())
        ->shipped_at->toEqual($start->copy()->addHours(2))
        ->delivered_at->toEqual($start->copy()->addHours(3));
});

it('leaves the order unchanged when the step it is at is asked for again', function (FulfillmentStatus $current) {
    $order = paidOrder();
    $staleCopy = Order::query()->findOrFail($order->id);
    advanceDelivery($order, $current);
    $before = [$order->fresh()->getAttributes(), OrderStatusChange::query()->count()];
    $this->travel(1)->hours();

    $repeated = moveDelivery($staleCopy, $current);

    expect($repeated->fulfillment_status)->toBe($current)
        ->and([$order->fresh()->getAttributes(), OrderStatusChange::query()->count()])->toBe($before);
})->with([FulfillmentStatus::Processing, FulfillmentStatus::Delivered]);

it('refuses a target that is not the next step', function (FulfillmentStatus $current, FulfillmentStatus $to) {
    $order = advanceDelivery(paidOrder(), $current);

    expectRefusedStep(fn () => moveDelivery($order, $to));

    expect($order->fresh()->fulfillment_status)->toBe($current);
})->with([
    'skipping a step' => [FulfillmentStatus::Unfulfilled, FulfillmentStatus::Shipped],
    'going back' => [FulfillmentStatus::Shipped, FulfillmentStatus::Processing],
    'the start itself' => [FulfillmentStatus::Unfulfilled, FulfillmentStatus::Unfulfilled],
]);

it('refuses an order that was cancelled after it was loaded', function () {
    Queue::fake([RefundOrder::class]);
    $order = paidOrder();
    $staleCopy = Order::query()->findOrFail($order->id);
    app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $order->user_id);

    expectRefusedStep(fn () => moveDelivery($staleCopy, FulfillmentStatus::Processing));

    expect($order->fresh()->fulfillment_status)->toBe(FulfillmentStatus::Unfulfilled);
});
