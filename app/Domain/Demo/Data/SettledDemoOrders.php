<?php

namespace App\Domain\Demo\Data;

use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;

/**
 * The orders for which the reset has done everything that needs Stripe, before it deletes them.
 */
final readonly class SettledDemoOrders
{
    /**
     * @param  list<int>  $closedPageIds  pending orders whose payment page can take no more money
     * @param  list<int>  $requestedRefundIds  orders whose waiting refund was asked for, with or without success
     */
    public function __construct(
        private array $closedPageIds,
        private array $requestedRefundIds,
    ) {}

    /**
     * False for an order that came to need Stripe since: deleting it would leave a page open or lose a refund.
     */
    public function covers(Order $order): bool
    {
        $hasOpenPage = $order->status === OrderStatus::PendingPayment && ! in_array($order->id, $this->closedPageIds, true);
        $hasForgottenRefund = $order->awaitsRefundRequest() && ! in_array($order->id, $this->requestedRefundIds, true);

        return ! $hasOpenPage && ! $hasForgottenRefund;
    }
}
