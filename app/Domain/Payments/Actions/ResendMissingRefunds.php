<?php

namespace App\Domain\Payments\Actions;

use App\Domain\Alerts\Queries\ResolvedRefundAlerts;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use Carbon\CarbonInterface;

/**
 * Queues RefundOrder again for orders that wait for a refund but have no refund id: the job was lost, or every
 * try failed. An order whose failed refund an admin has resolved is left alone.
 */
class ResendMissingRefunds
{
    public function __construct(private ResolvedRefundAlerts $resolvedRefundAlerts) {}

    /**
     * Looks at the refunds requested between the two times, both included.
     */
    public function handle(CarbonInterface $from, CarbonInterface $until): void
    {
        $waitingOrders = Order::query()
            ->select('id')
            ->where('payment_status', PaymentStatus::RefundPending)
            ->whereNull('stripe_refund_id')
            ->whereBetween('refund_requested_at', [$from, $until])
            ->whereNotExists($this->resolvedRefundAlerts->alerts()->whereColumn('admin_alerts.order_id', 'orders.id'))
            ->lazyById();

        foreach ($waitingOrders as $order) {
            // One failure is reported and does not stop the rest.
            rescue(function () use ($order): void {
                RefundOrder::dispatch($order);
            });
        }
    }
}
