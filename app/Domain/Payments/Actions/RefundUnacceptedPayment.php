<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Alerts\Actions\RaiseAdminAlert;
use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Inventory\Actions\ReleaseStock;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;

/**
 * Money arrived that the order cannot accept (US-CHK-05): the order moves to `refund_pending`, an admin is
 * alerted once, and the refund is requested after the commit. The store gets no credit and the shopper keeps
 * the cart. Runs in ProcessPaymentEvent's transaction, with the order already locked.
 */
class RefundUnacceptedPayment
{
    public function __construct(
        private TransitionOrder $transitionOrder,
        private ReleaseStock $releaseStock,
        private RaiseAdminAlert $raiseAdminAlert,
    ) {}

    /**
     * @param  OrderStatusReason  $reason  AmountMismatch for a pending order, OrderNotPayable for an expired one
     */
    public function handle(Order $order, OrderStatusReason $reason, PaymentEvent $paymentEvent): void
    {
        $order->update(['stripe_payment_intent_id' => $paymentEvent->payload['data']['object']['payment_intent']]);
        $this->transitionOrder->refundUnacceptedPayment($order, $reason, $paymentEvent);

        if ($reason === OrderStatusReason::AmountMismatch) {
            $this->releaseStock->handle($order, OrderActorType::Stripe);
        }

        $this->alert($order, $reason, $paymentEvent);
        RefundOrder::dispatch($order);
    }

    private function alert(Order $order, OrderStatusReason $reason, PaymentEvent $paymentEvent): void
    {
        [$type, $problem] = $reason === OrderStatusReason::AmountMismatch
            ? [AdminAlertType::AutoRefundAmountMismatch, 'the paid amount differs from the total, so the order was cancelled']
            : [AdminAlertType::AutoRefundOrderNotPayable, 'the payment arrived after the order had expired'];

        $this->raiseAdminAlert->handle(
            $type,
            "Order {$order->number}: {$problem}. The payment is refunded automatically.",
            order: $order,
            paymentEvent: $paymentEvent,
        );
    }
}
