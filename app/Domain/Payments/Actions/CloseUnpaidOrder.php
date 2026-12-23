<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\StripeGateway;
use App\Support\ApiException;

/**
 * Ends an order that was not paid (FR-030, spec §10.2). The payment page is closed first, so released
 * stock can never be paid for; that Stripe call runs outside any transaction. Closing an expired order
 * again changes nothing, and a payment that arrives first always wins.
 */
class CloseUnpaidOrder
{
    public function __construct(
        private StripeGateway $stripe,
        private ExpireOrder $expireOrder,
    ) {}

    /**
     * @throws CheckoutSessionCompleted when the shopper has already paid
     * @throws PaymentProviderUnavailable
     * @throws ApiException ILLEGAL_TRANSITION when the order was cancelled
     */
    public function handle(
        Order $order,
        OrderStatusReason $reason,
        OrderActorType $actorType = OrderActorType::System,
        ?int $actorId = null,
    ): Order {
        $order->refresh();

        // An order has no session when the request that created it died before Stripe answered.
        if ($order->status === OrderStatus::PendingPayment && $order->stripe_checkout_session_id !== null) {
            $this->stripe->expireCheckoutSession(ExpireSessionRequest::forOrder($order));
        }

        try {
            return $this->expireOrder->handle($order, $reason, $actorType, $actorId);
        } catch (ApiException $refusal) {
            // The order was confirmed before this call, or while Stripe was closing the page.
            throw $order->refresh()->status === OrderStatus::Confirmed
                ? new CheckoutSessionCompleted($order->number, $refusal)
                : $refusal;
        }
    }
}
