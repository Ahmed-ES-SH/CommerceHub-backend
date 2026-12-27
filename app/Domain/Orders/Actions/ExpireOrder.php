<?php

namespace App\Domain\Orders\Actions;

use App\Domain\Coupons\Actions\ReleaseCoupon;
use App\Domain\Inventory\Actions\ReleaseStock;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Models\PaymentEvent;
use App\Support\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Ends an unpaid order: `expired`, its stock released and its coupon use given back, in one
 * transaction (FR-030). Expiring an order twice changes nothing; a paid order is refused. The caller
 * closes the Stripe session first.
 */
class ExpireOrder
{
    public function __construct(
        private TransitionOrder $transitionOrder,
        private ReleaseStock $releaseStock,
        private ReleaseCoupon $releaseCoupon,
    ) {}

    /**
     * @param  OrderStatusReason|null  $reason  null when the payment page could not be opened: no
     *                                          reason in schema v6 describes that ending
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    public function handle(
        Order $order,
        ?OrderStatusReason $reason,
        OrderActorType $actorType = OrderActorType::System,
        ?int $actorId = null,
    ): Order {
        return $this->expire($order, new OrderTransition(
            status: OrderStatus::Expired,
            actorType: $actorType,
            actorId: $actorId,
            reason: $reason,
        ));
    }

    /**
     * Stripe reported the ending; the history links its event.
     *
     * @param  PaymentStatus|null  $paymentStatus  changes in the same update as the status, because the
     *                                             database refuses a pending order with a failed payment
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    public function afterPaymentEvent(
        Order $order,
        PaymentEvent $paymentEvent,
        OrderStatusReason $reason,
        ?PaymentStatus $paymentStatus = null,
    ): Order {
        return $this->expire($order, new OrderTransition(
            status: OrderStatus::Expired,
            paymentStatus: $paymentStatus,
            actorType: OrderActorType::Stripe,
            reason: $reason,
            paymentEvent: $paymentEvent,
        ));
    }

    private function expire(Order $order, OrderTransition $transition): Order
    {
        DB::transaction(function () use ($order, $transition): void {
            // Read under the lock: only the call that ends a pending order gives its coupon use back.
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            $this->transitionOrder->handle($order, $transition);
            $this->releaseStock->handle($order, $transition->actorType, $transition->actorId);

            if ($locked->status === OrderStatus::PendingPayment) {
                $this->releaseCoupon->handle($locked);
            }
        });

        return $order;
    }
}
