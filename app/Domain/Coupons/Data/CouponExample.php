<?php

namespace App\Domain\Coupons\Data;

use App\Domain\Checkout\Data\OrderTotals;
use App\Domain\Coupons\Enums\CouponExampleKind;
use App\Domain\Orders\Models\OrderItem;
use Illuminate\Support\Collection;

/**
 * One cart without and with a discount, or why there is none to show. Each kind fills only its own
 * fields (contracts/vendor.md §The example cart).
 */
final readonly class CouponExample
{
    /**
     * @param  Collection<int, OrderItem>|null  $items  an order's lines, or unsaved ones made from a product
     * @param  string|null  $orderNumber  null for a cart made from the products
     * @param  int|null  $subtotalCents  of an order below the minimum
     * @param  OrderTotals|null  $without  the cart without the discount
     * @param  OrderTotals|null  $with  the cart with it
     */
    public function __construct(
        public CouponExampleKind $kind,
        public ?Collection $items = null,
        public ?string $orderNumber = null,
        public ?int $subtotalCents = null,
        public ?int $minSubtotalCents = null,
        public ?OrderTotals $without = null,
        public ?OrderTotals $with = null,
    ) {}
}
