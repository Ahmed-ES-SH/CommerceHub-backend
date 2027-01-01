<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Checkout\Actions\ComputeOrderTotals;
use App\Domain\Checkout\Data\OrderTotals;
use App\Domain\Coupons\Actions\ConsumeCoupon;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Demo\Data\DemoRestoration;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * A sample order as checkout leaves it when the payment page opens: its lines, reserved stock, the
 * coupon's use and the first history row. It is StartCheckout without the cart and Stripe.
 */
class PlaceDemoOrder
{
    public function __construct(
        private readonly ComputeOrderTotals $computeOrderTotals,
        private readonly ReserveStock $reserveStock,
        private readonly ConsumeCoupon $consumeCoupon,
        private readonly RunDemoOrderStep $runStep,
    ) {}

    /**
     * @param  array{buyer: string, address: array<string, string>, hours_ago: int, lines: array<string, int>}  $sampleOrder
     * @param  Collection<string, ProductVariant>  $variants  by SKU
     */
    public function handle(DemoRestoration $demo, array $sampleOrder, Collection $variants, ?Coupon $coupon): Order
    {
        $buyer = $demo->people[$sampleOrder['buyer']];
        $placedAt = $demo->now->subHours($sampleOrder['hours_ago']);
        $items = collect($sampleOrder['lines'])->map(fn (int $quantity, string $sku): array => $this->item($variants[$sku], $quantity))->values();
        $totals = $this->computeOrderTotals->handle($items->sum('line_total_cents'), $coupon?->discount());

        $order = $buyer->orders()->create([
            'store_id' => $demo->store->id,
            'coupon_id' => $coupon?->id,
            'coupon_code' => $coupon?->code,
            'shipping_address' => ['recipient_name' => $buyer->name, ...$sampleOrder['address']],
            'reserved_until' => $placedAt->addMinutes(config('commerce.checkout_session_minutes')),
            ...$this->amounts($totals),
        ]);
        $this->reserve($order, $items, $coupon, $placedAt);

        return $order;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $items
     */
    private function reserve(Order $order, Collection $items, ?Coupon $coupon, CarbonImmutable $placedAt): void
    {
        $this->runStep->handle($order, $placedAt, function () use ($order, $items, $coupon): void {
            $order->items()->createMany($items->all());
            $this->reserveStock->handle($order, OrderActorType::Customer, $order->user_id);

            if ($coupon !== null) {
                $this->consumeCoupon->handle($coupon);
            }

            $order->statusChanges()->create([
                'axis' => OrderStatusAxis::Status,
                'from_value' => null,
                'to_value' => OrderStatus::PendingPayment->value,
                'actor_type' => OrderActorType::Customer,
                'actor_id' => $order->user_id,
            ]);
        }, ['created_at']);
    }

    /**
     * @return array<string, int>
     */
    private function amounts(OrderTotals $totals): array
    {
        return [
            'subtotal_cents' => $totals->subtotalCents,
            'discount_cents' => $totals->discountCents,
            'shipping_cents' => $totals->shippingCents,
            'tax_cents' => $totals->taxCents,
            'grand_total_cents' => $totals->grandTotalCents,
            'platform_fee_cents' => $totals->platformFeeCents,
            'tax_rate_bps' => $totals->taxRateBps,
            'platform_fee_bps' => $totals->platformFeeBps,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function item(ProductVariant $variant, int $quantity): array
    {
        return [
            'store_id' => $variant->store_id,
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label(),
            'sku' => $variant->sku,
            'unit_price_cents' => $variant->price_cents,
            'quantity' => $quantity,
            'line_total_cents' => $variant->price_cents * $quantity,
        ];
    }
}
