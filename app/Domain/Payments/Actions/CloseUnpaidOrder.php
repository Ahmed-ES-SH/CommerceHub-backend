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
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Ends an order that was not paid (FR-030, spec §10.2). The payment page is closed first, so released
 * stock can never be paid for; that Stripe call runs outside any transaction. The order then ends
 * under its lock, and only if no page was saved in the meantime. Closing an expired order again
 * changes nothing, and a payment that arrives first always wins.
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
        $expire = fn (): Order => $this->expireOrder->handle($order, $reason, $actorType, $actorId);

        // An order only ever gets one page, so a page that appeared during the first try is the last.
        if (! $this->closeThenExpire($order, $expire)) {
            $this->closeThenExpire($order, $expire);
        }

        return $order;
    }

    /**
     * @param  Closure(): Order  $expire
     * @return bool false when a page was saved after this try read the order, so nothing was ended
     *
     * @throws ApiException
     */
    private function closeThenExpire(Order $order, Closure $expire): bool
    {
        $order->refresh();
        $readSessionId = $order->stripe_checkout_session_id;

        // An order has no session while Stripe is still answering, or when that request died.
        if ($order->status === OrderStatus::PendingPayment && $readSessionId !== null) {
            $this->stripe->expireCheckoutSession(ExpireSessionRequest::forOrder($order));
        }

        try {
            return $this->expireUnlessPageChanged($order, $readSessionId, $expire);
        } catch (ApiException $refusal) {
            // The order was confirmed before this call, or while Stripe was closing the page.
            throw $order->refresh()->status === OrderStatus::Confirmed
                ? new CheckoutSessionCompleted($order->number, $refusal)
                : $refusal;
        }
    }

    /**
     * StartCheckout saves a page under the same lock, so no page can appear between the check and the
     * ending.
     *
     * @param  Closure(): Order  $expire
     * @return bool false when the pending order got another page than the one read, so it was not ended
     *
     * @throws ApiException ILLEGAL_TRANSITION when the order is confirmed or cancelled
     */
    private function expireUnlessPageChanged(Order $order, ?string $readSessionId, Closure $expire): bool
    {
        return DB::transaction(function () use ($order, $readSessionId, $expire): bool {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            if ($locked->status === OrderStatus::PendingPayment && $locked->stripe_checkout_session_id !== $readSessionId) {
                return false;
            }

            $expire();

            return true;
        });
    }
}
