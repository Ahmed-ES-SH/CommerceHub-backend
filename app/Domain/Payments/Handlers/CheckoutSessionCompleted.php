<?php

namespace App\Domain\Payments\Handlers;

use App\Domain\Cart\Models\CartItem;
use App\Domain\Inventory\Actions\CommitStock;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\RefundUnacceptedPayment;
use App\Domain\Payments\Exceptions\PaymentEventNotApplicable;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\Queries\LockSessionOrder;
use App\Mail\OrderConfirmed;
use Illuminate\Support\Facades\Mail;

/**
 * A shopper finished the payment page, or a delayed payment succeeded. A payment of the total confirms
 * the pending order (US-CHK-03, FR-025); a wrong amount or an expired order is refunded (US-CHK-05).
 */
class CheckoutSessionCompleted implements PaymentEventHandler
{
    public function __construct(
        private LockSessionOrder $lockSessionOrder,
        private RefundUnacceptedPayment $refundUnacceptedPayment,
        private CommitStock $commitStock,
        private TransitionOrder $transitionOrder,
        private RecordSaleCredit $recordSaleCredit,
    ) {}

    public function handle(PaymentEvent $paymentEvent): void
    {
        $order = $this->lockSessionOrder->handle($paymentEvent);

        if (! $paymentEvent->reportsPayment()) {
            throw new PaymentEventNotApplicable("Order {$order->number}: the Checkout Session is not paid.", isExpected: true);
        }

        $isPending = $order->status === OrderStatus::PendingPayment;

        match (true) {
            $isPending && $this->paysTotal($paymentEvent, $order) => $this->confirm($order, $paymentEvent),
            $isPending => $this->refundUnacceptedPayment->handle($order, OrderStatusReason::AmountMismatch, $paymentEvent),
            $this->isExpiredUnpaid($order) => $this->refundUnacceptedPayment->handle($order, OrderStatusReason::OrderNotPayable, $paymentEvent),
            default => throw new PaymentEventNotApplicable("Order {$order->number}: its payment was already handled.", isExpected: true),
        };
    }

    private function paysTotal(PaymentEvent $paymentEvent, Order $order): bool
    {
        $session = $paymentEvent->payload['data']['object'];

        return $session['amount_total'] === $order->grand_total_cents
            && strtoupper($session['currency']) === $order->currency;
    }

    private function isExpiredUnpaid(Order $order): bool
    {
        return $order->status === OrderStatus::Expired
            && in_array($order->payment_status, [PaymentStatus::Unpaid, PaymentStatus::Failed], true);
    }

    /**
     * Commits the stock, confirms the order, credits the store and takes the ordered variants out of the
     * shopper's cart, all in ProcessPaymentEvent's transaction. The shopper is emailed after its commit.
     */
    private function confirm(Order $order, PaymentEvent $paymentEvent): void
    {
        $this->commitStock->handle($order);
        $order->update(['stripe_payment_intent_id' => $paymentEvent->payload['data']['object']['payment_intent']]);
        $this->transitionOrder->handle($order, new OrderTransition(
            status: OrderStatus::Confirmed,
            paymentStatus: PaymentStatus::Paid,
            actorType: OrderActorType::Stripe,
            paymentEvent: $paymentEvent,
        ));
        $this->recordSaleCredit->handle($order);
        $this->clearOrderedCartItems($order);
        Mail::to($order->user)->queue(new OrderConfirmed($order));
    }

    private function clearOrderedCartItems(Order $order): void
    {
        CartItem::query()
            ->where('user_id', $order->user_id)
            ->whereIn('variant_id', $order->items()->select('variant_id'))
            ->delete();
    }
}
