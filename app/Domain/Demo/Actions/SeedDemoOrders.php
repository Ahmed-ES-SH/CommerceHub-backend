<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Demo\Data\DemoRestoration;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\CommitStock;
use App\Domain\Inventory\Actions\RestockOrder;
use App\Domain\Ledger\Actions\RecordRefundDebit;
use App\Domain\Ledger\Actions\RecordSaleCredit;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Orders\Actions\AdvanceFulfillment;
use App\Domain\Orders\Actions\ExpireOrder;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * The demo store's sample orders. Each one lives its life through the same actions as a real order,
 * so its stock movements, coupon use, history and ledger entries are what the real flow writes.
 * Only Stripe, its events, the emails and the alerts are left out.
 */
class SeedDemoOrders
{
    private const int PaidAfterMinutes = 3;

    private const int CancelledAfterHours = 3;

    private const int RefundedAfterMinutes = 2;

    /**
     * Each delivery step => the hours from the order to it, and the order's column for it.
     */
    private const array DeliverySteps = [
        'processing' => [6, []],
        'shipped' => [28, ['shipped_at']],
        'delivered' => [96, ['delivered_at']],
    ];

    public function __construct(
        private readonly PlaceDemoOrder $placeDemoOrder,
        private readonly RunDemoOrderStep $runStep,
        private readonly CommitStock $commitStock,
        private readonly TransitionOrder $transitionOrder,
        private readonly RecordSaleCredit $recordSaleCredit,
        private readonly AdvanceFulfillment $advanceFulfillment,
        private readonly RestockOrder $restockOrder,
        private readonly RecordRefundDebit $recordRefundDebit,
        private readonly ExpireOrder $expireOrder,
    ) {}

    /**
     * The units of each option that stay sold: a cancelled or expired order gives its units back.
     *
     * @param  list<array{ends: string, lines: array<string, int>}>  $orders
     * @return array<string, int> by SKU
     */
    public function unitsSold(array $orders): array
    {
        $unitsSold = [];

        foreach ($orders as $order) {
            if (in_array($order['ends'], ['cancelled', 'expired'], true)) {
                continue;
            }

            foreach ($order['lines'] as $sku => $quantity) {
                $unitsSold[$sku] = ($unitsSold[$sku] ?? 0) + $quantity;
            }
        }

        return $unitsSold;
    }

    /**
     * @param  list<array{buyer: string, address: array<string, string>, hours_ago: int, ends: string, lines: array<string, int>, coupon?: string}>  $orders
     * @param  Collection<string, ProductVariant>  $variants  by SKU
     * @param  Collection<string, Coupon>  $coupons  by code
     */
    public function handle(DemoRestoration $demo, array $orders, Collection $variants, Collection $coupons): void
    {
        // Oldest first, so that ids and order numbers follow the dates.
        foreach (collect($orders)->sortByDesc('hours_ago') as $sampleOrder) {
            $coupon = isset($sampleOrder['coupon']) ? $coupons[$sampleOrder['coupon']] : null;
            $order = $this->placeDemoOrder->handle($demo, $sampleOrder, $variants, $coupon);
            $placedAt = $demo->now->subHours($sampleOrder['hours_ago']);

            if ($sampleOrder['ends'] === 'expired') {
                $this->expire($order, $placedAt->addMinutes(config('commerce.checkout_session_minutes')));

                continue;
            }

            $this->pay($order, $placedAt->addMinutes(self::PaidAfterMinutes));

            if ($sampleOrder['ends'] === 'cancelled') {
                $this->cancel($order, $demo->people[$sampleOrder['buyer']], $placedAt->addHours(self::CancelledAfterHours));
            } else {
                $this->deliver($order, $sampleOrder['ends'], $demo->store->owner_id, $placedAt);
            }
        }
    }

    private function pay(Order $order, CarbonImmutable $at): void
    {
        $this->runStep->handle($order, $at, function () use ($order, $at): void {
            $this->commitStock->handle($order);
            $this->transitionOrder->handle($order, new OrderTransition(
                status: OrderStatus::Confirmed,
                paymentStatus: PaymentStatus::Paid,
                actorType: OrderActorType::Stripe,
            ));
            // The hold on the store's share counts from the payment, so its date is set before the credit.
            $order->forceFill(['paid_at' => $at]);
            $this->recordSaleCredit->handle($order);
        }, ['paid_at']);
    }

    private function deliver(Order $order, string $reached, int $vendorId, CarbonImmutable $placedAt): void
    {
        if ($reached === FulfillmentStatus::Unfulfilled->value) {
            return;
        }

        foreach (self::DeliverySteps as $step => [$hours, $columns]) {
            $this->runStep->handle($order, $placedAt->addHours($hours), function () use ($order, $step, $vendorId): void {
                $this->advanceFulfillment->handle($order, FulfillmentStatus::from($step), $vendorId);
            }, $columns);

            if ($step === $reached) {
                return;
            }
        }
    }

    /**
     * The buyer cancels before the seller starts, and Stripe confirms the refund shortly after. It
     * is CancelPaidOrder without its request to Stripe.
     */
    private function cancel(Order $order, User $buyer, CarbonImmutable $at): void
    {
        $this->runStep->handle($order, $at, function () use ($order, $buyer): void {
            $this->transitionOrder->handle($order, new OrderTransition(
                status: OrderStatus::Cancelled,
                paymentStatus: PaymentStatus::RefundPending,
                actorType: OrderActorType::Customer,
                actorId: $buyer->id,
                reason: OrderStatusReason::CustomerCancelled,
            ));
            $this->restockOrder->handle($order, OrderActorType::Customer, $buyer->id);
            $this->recordRefundDebit->handle($order);
        }, ['cancelled_at', 'refund_requested_at']);
        $this->dateRefundDebit($order, $at);

        $this->runStep->handle($order, $at->addMinutes(self::RefundedAfterMinutes), function () use ($order): void {
            $this->transitionOrder->handle($order, new OrderTransition(
                paymentStatus: PaymentStatus::Refunded,
                actorType: OrderActorType::Stripe,
            ));
        }, ['refunded_at']);
    }

    /**
     * RecordRefundDebit compares the credit's date with the present; here the comparison is with the
     * day of the cancellation.
     */
    private function dateRefundDebit(Order $order, CarbonImmutable $cancelledAt): void
    {
        $credit = $order->ledgerEntries()->where('type', LedgerEntryType::SaleCredit)->sole();

        $order->ledgerEntries()
            ->where('type', LedgerEntryType::RefundDebit)
            ->update(['available_at' => $credit->available_at->max($cancelledAt)]);
    }

    /**
     * The payment page ran out of time, as Stripe reports it.
     */
    private function expire(Order $order, CarbonImmutable $at): void
    {
        $this->runStep->handle($order, $at, function () use ($order): void {
            $this->expireOrder->handle($order, OrderStatusReason::SessionExpired, OrderActorType::Stripe);
        }, ['expired_at']);
    }
}
