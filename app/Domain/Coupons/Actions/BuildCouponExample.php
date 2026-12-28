<?php

namespace App\Domain\Coupons\Actions;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Checkout\Actions\ComputeOrderTotals;
use App\Domain\Coupons\Data\CouponExample;
use App\Domain\Coupons\Data\Discount;
use App\Domain\Coupons\Enums\CouponExampleKind;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Shows what a discount does to a cart (contracts/vendor.md §The example cart). It saves nothing,
 * and both totals are computed as checkout computes them.
 */
class BuildCouponExample
{
    private const int MAX_PIECES = 10;

    public function __construct(private ComputeOrderTotals $computeOrderTotals) {}

    /**
     * The cart of the coupon's newest order that didn't expire, or one made from the store's products
     * without such an order.
     *
     * @param  Coupon|null  $coupon  the saved coupon the rules belong to, of this store
     */
    public function handle(Store $store, Discount $discount, ?int $minSubtotalCents, ?Coupon $coupon): CouponExample
    {
        $order = $coupon?->holdingOrders()
            ->with(Order::itemRelations())
            ->sorted()
            ->first();

        if ($order === null) {
            return $this->fromProducts($store, $discount, $minSubtotalCents);
        }

        if ($order->subtotal_cents < ($minSubtotalCents ?? 0)) {
            return new CouponExample(
                CouponExampleKind::OrderBelowMinimum,
                items: $order->items,
                orderNumber: $order->number,
                subtotalCents: $order->subtotal_cents,
                minSubtotalCents: $minSubtotalCents,
            );
        }

        return $this->cart($order->items, $order->subtotal_cents, $discount, $order->number);
    }

    /**
     * The fewest pieces of the store's newest product on sale that reach the minimum. Stock plays no
     * part.
     */
    public function fromProducts(Store $store, Discount $discount, ?int $minSubtotalCents): CouponExample
    {
        $variant = $this->variantOfNewestProduct($store);

        if ($variant === null) {
            return new CouponExample(CouponExampleKind::NoProducts);
        }

        $pieces = collect(range(1, self::MAX_PIECES))
            ->first(fn (int $count): bool => $count * $variant->price_cents >= ($minSubtotalCents ?? 0));

        if ($pieces === null) {
            return new CouponExample(CouponExampleKind::BelowMinimum, minSubtotalCents: $minSubtotalCents);
        }

        $item = $this->itemOf($variant, $pieces);

        return $this->cart(collect([$item]), $item->line_total_cents, $discount);
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     */
    private function cart(Collection $items, int $subtotalCents, Discount $discount, ?string $orderNumber = null): CouponExample
    {
        return new CouponExample(
            CouponExampleKind::Cart,
            items: $items,
            orderNumber: $orderNumber,
            without: $this->computeOrderTotals->handle($subtotalCents),
            with: $this->computeOrderTotals->handle($subtotalCents, $discount),
        );
    }

    /**
     * The first active variant of the newest active product that has one, with its product and photos.
     */
    private function variantOfNewestProduct(Store $store): ?ProductVariant
    {
        $onSale = fn (Builder|HasMany $variants) => $variants->where('status', VariantStatus::Active);
        $product = $store->products()
            ->where('status', ProductStatus::Active)
            ->whereHas('variants', $onSale)
            ->with([
                // The relations sort by position and `sort_order`; the id decides between equal ones.
                'variants' => fn (HasMany $variants) => $onSale($variants)->orderBy('id'),
                'images' => fn (HasMany $images) => $images->orderBy('id'),
            ])
            ->latest()
            ->orderByDesc('id')
            ->first();

        return $product?->variants->first()->setRelation('product', $product);
    }

    /**
     * The line an order of the variant would have. It is never saved.
     */
    private function itemOf(ProductVariant $variant, int $quantity): OrderItem
    {
        $item = new OrderItem([
            'variant_id' => $variant->id,
            'product_name' => $variant->product->name,
            'variant_label' => $variant->label(),
            'quantity' => $quantity,
            'line_total_cents' => $variant->price_cents * $quantity,
        ]);

        return $item->setRelation('variant', $variant);
    }
}
