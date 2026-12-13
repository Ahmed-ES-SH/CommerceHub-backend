<?php

namespace App\Domain\Payments\Handlers;

use App\Domain\Cart\Models\CartItem;
use App\Domain\Inventory\Actions\CommitStock;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Exceptions\PaymentEventNotApplicable;
use App\Domain\Payments\Models\PaymentEvent;

/**
 * A shopper paid (US-CHK-03, FR-025): commits the stock, confirms the order, credits the store and
 * takes the ordered variants out of the shopper's cart, all in ProcessPaymentEvent's transaction.
 */
class CheckoutSessionCompleted implements PaymentEventHandler
{
    public function __construct(
        private CommitStock $commitStock,
        private TransitionOrder $transitionOrder,
        private RecordSaleCredit $recordSaleCredit,
    ) {}

    public function handle(PaymentEvent $paymentEvent): void
    {
        $session = $paymentEvent->payload['data']['object'];
        $order = Order::query()->lockForUpdate()->find($paymentEvent->order_id);

        $this->ensureConfirmable($order, $session);

        $this->commitStock->handle($order);
        $order->update(['stripe_payment_intent_id' => $session['payment_intent']]);
        $this->transitionOrder->handle($order, new OrderTransition(
            status: OrderStatus::Confirmed,
            paymentStatus: PaymentStatus::Paid,
            actorType: OrderActorType::Stripe,
            paymentEvent: $paymentEvent,
        ));
        $this->recordSaleCredit->handle($order);
        $this->clearOrderedCartItems($order);
    }

    /**
     * @param  array<string, mixed>  $session
     *
     * @phpstan-assert Order $order
     *
     * @throws PaymentEventNotApplicable
     */
    private function ensureConfirmable(?Order $order, array $session): void
    {
        $mismatch = match (true) {
            $order === null => 'The Checkout Session names no known order.',
            $session['payment_status'] !== 'paid' => "Order {$order->number}: the Checkout Session is not paid.",
            $order->status !== OrderStatus::PendingPayment => "Order {$order->number} is no longer pending payment.",
            $session['amount_total'] !== $order->grand_total_cents => "Order {$order->number}: the paid amount differs from the total.",
            default => null,
        };

        if ($mismatch !== null) {
            throw new PaymentEventNotApplicable($mismatch);
        }
    }

    private function clearOrderedCartItems(Order $order): void
    {
        CartItem::query()
            ->where('user_id', $order->user_id)
            ->whereIn('variant_id', $order->items()->select('variant_id'))
            ->delete();
    }
}
