<?php

namespace App\Domain\Payments\Jobs;

use App\Domain\Alerts\Actions\RaiseAdminAlert;
use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Queries\ResolvedRefundAlerts;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Data\RefundRequest;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\StripeGateway;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\DeleteWhenMissingModels;
use Illuminate\Queue\Attributes\Tries;

/**
 * Asks Stripe to give an order's payment back (FR-032). Safe to send more than once: the request keeps one
 * key per order, and an order that no longer needs it is left alone, as is one whose failed refund an admin
 * has resolved, also by a try that was already waiting then. Only Stripe's refund events change the payment
 * status (RefundUpdated), so a request that keeps failing leaves the order `refund_pending`. The one
 * exception is a sample order of the demo store, which has no payment and is marked `refunded` here.
 */
#[Tries(5)]
#[Backoff(10, 30, 60, 120)]
#[DeleteWhenMissingModels]
class RefundOrder implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order)
    {
        $this->afterCommit();
    }

    /**
     * @throws PaymentProviderUnavailable
     */
    public function handle(StripeGateway $stripe): void
    {
        if (! $this->needsRefundRequest()) {
            return;
        }

        if ($this->isSampleOrder()) {
            app(TransitionOrder::class)->handle($this->order, new OrderTransition(
                paymentStatus: PaymentStatus::Refunded,
                actorType: OrderActorType::System,
            ));

            return;
        }

        $refundId = $stripe->createRefund(RefundRequest::forOrder($this->order));

        // A webhook may have saved the refund while Stripe was answering.
        Order::query()
            ->whereKey($this->order->id)
            ->whereNull('stripe_refund_id')
            ->update(['stripe_refund_id' => $refundId]);
    }

    /**
     * Called by the queue once every try has failed.
     */
    public function failed(): void
    {
        if (! $this->needsRefundRequest()) {
            return;
        }

        app(RaiseAdminAlert::class)->handle(
            AdminAlertType::RefundFailed,
            "Order {$this->order->number}: the refund request to Stripe keeps failing. Stripe may have made the refund, so check there before you refund by hand.",
            order: $this->order,
        );
    }

    private function needsRefundRequest(): bool
    {
        $this->order->refresh();

        return $this->order->payment_status === PaymentStatus::RefundPending
            && $this->order->stripe_refund_id === null
            && app(ResolvedRefundAlerts::class)->alerts()->where('order_id', $this->order->id)->doesntExist();
    }

    /**
     * The demo's sample orders were never paid through Stripe. A real purchase in the demo store was, and
     * an order of another store without a payment is a fault that has to surface.
     */
    private function isSampleOrder(): bool
    {
        return $this->order->stripe_payment_intent_id === null && $this->order->store->is_demo;
    }
}
