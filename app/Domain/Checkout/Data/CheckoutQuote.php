<?php

namespace App\Domain\Checkout\Data;

use App\Domain\Cart\Data\CartStoreGroup;
use App\Domain\Cart\Support\CartHash;
use App\Domain\Coupons\Data\CouponCheck;
use App\Domain\Coupons\Models\Coupon;

/**
 * What checking out one store's cart costs right now.
 */
final readonly class CheckoutQuote
{
    /**
     * @param  CouponCheck|null  $couponCheck  null when no code was sent
     */
    public function __construct(
        public CartStoreGroup $cart,
        public OrderTotals $totals,
        public ?CouponCheck $couponCheck,
    ) {}

    /**
     * The coupon whose discount the totals include.
     */
    public function appliedCoupon(): ?Coupon
    {
        return $this->couponCheck?->appliedCoupon();
    }

    /**
     * `orders.cart_hash` of an order made from this quote.
     */
    public function cartHash(): string
    {
        return CartHash::of($this->cart->quantities(), $this->appliedCoupon()?->code);
    }
}
