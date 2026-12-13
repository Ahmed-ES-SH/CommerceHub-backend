<?php

namespace App\Domain\Checkout\Actions;

use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\StripeGateway;
use App\Support\ApiException;

/**
 * The shopper gives up a pending order (FR-030, spec §10.2). The payment page is closed first, so
 * released stock can never be paid for; that Stripe call runs outside any transaction.
 */
class AbandonPendingOrder
{
    public function __construct(
        private StripeGateway $stripe,
        private ExpireOrder $expireOrder,
    ) {}

    /**
     * @throws ApiException ORDER_ALREADY_PAID, PAYMENT_PROVIDER_UNAVAILABLE or ILLEGAL_TRANSITION
     */
    public function handle(Order $order): Order
    {
        // An order has no session when the request that created it died before Stripe answered.
        if ($order->stripe_checkout_session_id !== null) {
            $this->stripe->expireCheckoutSession(ExpireSessionRequest::forOrder($order));
        }

        return $this->expireOrder->handle($order, OrderStatusReason::CustomerAbandoned, OrderActorType::Customer, $order->user_id);
    }
}
