<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Demo\Data\SettledDemoOrders;
use App\Domain\Demo\Queries\DemoResetOrders;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\CloseUnpaidOrder;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\StripeGateway;
use App\Support\SecretRedactor;
use Illuminate\Support\Facades\Log;

/**
 * Does what needs Stripe for the orders the demo reset is about to delete, outside any transaction:
 * closes the payment pages of the unpaid ones, so no money arrives for an order that is gone, and asks
 * for the refunds that still wait, whose job would be dropped together with the order.
 */
class SettleDemoOrders
{
    /**
     * Stripe ends a page by itself when the time to pay is over; after this long there is nothing to ask.
     */
    private const int PageSurelyEndedAfterMinutes = 60;

    public function __construct(
        private readonly DemoResetOrders $demoResetOrders,
        private readonly CloseUnpaidOrder $closeUnpaidOrder,
        private readonly StripeGateway $stripe,
    ) {}

    /**
     * @throws PaymentProviderUnavailable when a page can't be closed
     */
    public function handle(): SettledDemoOrders
    {
        return new SettledDemoOrders($this->closePages(), $this->requestRefunds());
    }

    /**
     * @return list<int> the ids of the orders that were pending
     */
    private function closePages(): array
    {
        $pendingOrders = $this->demoResetOrders->all()->where('status', OrderStatus::PendingPayment)->orderBy('id')->get();

        foreach ($pendingOrders as $order) {
            if ($order->reserved_until->greaterThanOrEqualTo(now()->subMinutes(self::PageSurelyEndedAfterMinutes))) {
                $this->close($order);
            }
        }

        return $pendingOrders->modelKeys();
    }

    /**
     * @throws PaymentProviderUnavailable
     */
    private function close(Order $order): void
    {
        try {
            $this->closeUnpaidOrder->handle($order, OrderStatusReason::SessionExpired);
        } catch (CheckoutSessionCompleted) {
            // A paid page takes no more money, which is all the reset needs: the order is deleted as it is.
        }
    }

    /**
     * One request that keeps failing must not stop the demo from being reset every night.
     *
     * @return list<int> the ids of the orders that waited for a refund
     */
    private function requestRefunds(): array
    {
        $waitingOrders = $this->demoResetOrders->all()->awaitingRefundRequest()->with(['store', 'user'])->orderBy('id')->get();

        foreach ($waitingOrders as $order) {
            try {
                // The job's own code, so the request has the same idempotency key as a queued try.
                (new RefundOrder($order))->handle($this->stripe);
            } catch (PaymentProviderUnavailable $exception) {
                Log::error("The demo reset could not request the refund of order {$order->number} and deletes the order without it.", [
                    'payment_intent' => $order->stripe_payment_intent_id,
                    'error' => SecretRedactor::redact($exception->getPrevious()?->getMessage() ?? $exception->getMessage()),
                ]);
            }
        }

        return $waitingOrders->modelKeys();
    }
}
