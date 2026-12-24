<?php

namespace App\Domain\Orders\Actions;

use App\Domain\Inventory\Actions\RestockOrder;
use App\Domain\Ledger\Actions\RecordRefundDebit;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Support\ApiException;
use App\Support\ErrorCode;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * Cancels a paid order that nobody has started to prepare, and gives the money back (US-ORD-03):
 * `cancelled` and `refund_pending`, the items back in stock and the store's share taken back, all in
 * one transaction. Stripe is asked for the refund, and the store's public pages are refreshed, only
 * after the commit. A coupon is not given back. Who is allowed to ask is checked before this.
 */
class CancelPaidOrder
{
    public function __construct(
        private TransitionOrder $transitionOrder,
        private RestockOrder $restockOrder,
        private RecordRefundDebit $recordRefundDebit,
    ) {}

    /**
     * Asking again from the same side returns the order unchanged, so a request can be repeated. Another
     * side is refused, so that nobody reads someone else's cancellation as their own.
     *
     * @param  OrderActorType  $side  Customer, Vendor or Admin
     *
     * @throws ApiException ORDER_NOT_CANCELLABLE
     */
    public function handle(Order $order, OrderActorType $side, int $actorId): Order
    {
        $cancellation = new OrderTransition(
            status: OrderStatus::Cancelled,
            paymentStatus: PaymentStatus::RefundPending,
            actorType: $side,
            actorId: $actorId,
            reason: $this->reasonFor($side),
        );

        DB::transaction(function () use ($order, $cancellation): void {
            // Everything is decided from the locked row: the delivery may have started meanwhile.
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->statusChanges()->where('reason', $cancellation->reason)->exists()) {
                return;
            }

            $this->ensureCancellable($locked);
            $this->cancel($locked, $cancellation);
        });

        return $order->refresh();
    }

    private function reasonFor(OrderActorType $side): OrderStatusReason
    {
        return match ($side) {
            OrderActorType::Customer => OrderStatusReason::CustomerCancelled,
            OrderActorType::Vendor => OrderStatusReason::VendorCancelled,
            OrderActorType::Admin => OrderStatusReason::AdminCancelled,
        };
    }

    /**
     * @throws ApiException ORDER_NOT_CANCELLABLE
     */
    private function ensureCancellable(Order $order): void
    {
        $isCancellable = $order->status === OrderStatus::Confirmed
            && $order->payment_status === PaymentStatus::Paid
            && $order->fulfillment_status === FulfillmentStatus::Unfulfilled;

        if (! $isCancellable) {
            throw new ApiException(ErrorCode::OrderNotCancellable, "Order {$order->number} can no longer be cancelled.");
        }
    }

    private function cancel(Order $order, OrderTransition $transition): void
    {
        $this->transitionOrder->handle($order, $transition);
        $this->restockOrder->handle($order, $transition->actorType, $transition->actorId);
        $this->recordRefundDebit->handle($order);

        // The job itself waits for the commit.
        RefundOrder::dispatch($order);
        // An item that was sold out may be for sale again. The store's tag covers its products.
        $store = $order->store;
        DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
    }
}
