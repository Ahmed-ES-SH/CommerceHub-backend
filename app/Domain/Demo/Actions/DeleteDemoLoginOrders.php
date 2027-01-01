<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Coupons\Actions\ReleaseCoupon;
use App\Domain\Demo\Data\SettledDemoOrders;
use App\Domain\Demo\Exceptions\DemoOrdersChanged;
use App\Domain\Demo\Queries\DemoResetOrders;
use App\Domain\Inventory\Actions\ReleaseStock;
use App\Domain\Inventory\Actions\RestockOrder;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\IgnoreWaitingPaymentEvents;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

/**
 * Takes back what the demo logins ordered in the sample stores, as if they had never ordered it: the
 * units, the coupon's use and the money. Each order in its own short transaction, so checkouts of
 * those stores never wait for long.
 */
class DeleteDemoLoginOrders
{
    public function __construct(
        private readonly DemoResetOrders $demoResetOrders,
        private readonly LockOrdersForDeletion $lockOrdersForDeletion,
        private readonly ReleaseStock $releaseStock,
        private readonly RestockOrder $restockOrder,
        private readonly ReleaseCoupon $releaseCoupon,
        private readonly IgnoreWaitingPaymentEvents $ignoreWaitingPaymentEvents,
    ) {}

    /**
     * @throws DemoOrdersChanged when one of them needs Stripe again; the orders before it stay deleted
     */
    public function handle(SettledDemoOrders $settled): void
    {
        foreach ($this->demoResetOrders->ofDemoLoginsInSampleStores()->orderBy('id')->pluck('id') as $orderId) {
            DB::transaction(fn () => $this->delete($orderId, $settled));
        }
    }

    private function delete(int $orderId, SettledDemoOrders $settled): void
    {
        $order = $this->lockOrdersForDeletion->handle($this->demoResetOrders->ofDemoLoginsInSampleStores()->whereKey($orderId))->sole();

        if (! $settled->covers($order)) {
            throw new DemoOrdersChanged;
        }

        $this->giveBack($order);
        $this->ignoreWaitingPaymentEvents->handle([$order->id]);
        // Ledger entries hold their order; the database takes the rest with it, the stock movements too.
        $order->ledgerEntries()->delete();
        $order->delete();

        $store = $order->store;
        DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
    }

    /**
     * Each stock move applies only to lines in its state, so nothing returns twice: a live reservation is
     * released, and units that were sold and not yet restocked come back. An expired order gave its
     * coupon's use back when it expired.
     */
    private function giveBack(Order $order): void
    {
        $this->releaseStock->handle($order);
        $this->restockOrder->handle($order);

        if ($order->status !== OrderStatus::Expired) {
            $this->releaseCoupon->handle($order);
        }
    }
}
