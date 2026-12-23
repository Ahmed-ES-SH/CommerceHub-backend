<?php

namespace App\Console\Commands;

use App\Domain\Alerts\Actions\RaiseAdminAlert;
use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\CloseUnpaidOrder;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use Illuminate\Console\Command;

/**
 * The safety net for unpaid orders whose `checkout.session.expired` webhook never arrived (FR-IN-2):
 * ends them, so their stock is not held forever.
 */
class ExpireStaleOrders extends Command
{
    protected $signature = 'orders:expire-stale';

    protected $description = 'End pending orders whose time to pay is over and release their stock';

    public function handle(CloseUnpaidOrder $closeUnpaidOrder, RaiseAdminAlert $raiseAdminAlert): int
    {
        $staleOrders = Order::query()
            ->where('status', OrderStatus::PendingPayment)
            ->where('reserved_until', '<=', now()->subMinutes(config('commerce.stale_order_grace_minutes')))
            ->orderBy('reserved_until')
            ->limit(config('commerce.stale_order_batch_size'))
            ->get();

        foreach ($staleOrders as $order) {
            // One failure is reported and does not stop the rest.
            rescue(fn () => $this->end($order, $closeUnpaidOrder, $raiseAdminAlert));
        }

        return self::SUCCESS;
    }

    private function end(Order $order, CloseUnpaidOrder $closeUnpaidOrder, RaiseAdminAlert $raiseAdminAlert): void
    {
        try {
            $closeUnpaidOrder->handle($order, OrderStatusReason::SessionExpired);
        } catch (CheckoutSessionCompleted) {
            // The webhook may have confirmed the order in the meantime. If it did not, it is lost or failing.
            if ($order->refresh()->status === OrderStatus::PendingPayment) {
                $raiseAdminAlert->handle(
                    AdminAlertType::WebhookProcessingFailed,
                    "Order {$order->number}: Stripe's payment page was completed, but the order still waits for payment.",
                    order: $order,
                );
            }
        }
    }
}
