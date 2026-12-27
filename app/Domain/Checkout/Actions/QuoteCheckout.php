<?php

namespace App\Domain\Checkout\Actions;

use App\Domain\Cart\Queries\AccountCart;
use App\Domain\Checkout\Data\CheckoutQuote;
use App\Domain\Coupons\Actions\CheckCouponEligibility;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * Prices one store's part of the account cart. StartCheckout builds the order from the same quote,
 * so the charged total is the one shown (SC-008). A refused coupon never fails the quote: its totals
 * are the ones without a discount, and the quote says why.
 */
class QuoteCheckout
{
    public function __construct(
        private AccountCart $accountCart,
        private CheckCouponEligibility $checkCouponEligibility,
        private ComputeOrderTotals $computeOrderTotals,
    ) {}

    /**
     * @param  string|null  $couponCode  as CouponCode::read() gives it
     *
     * @throws ApiException CART_EMPTY
     */
    public function handle(User $user, Store $store, ?string $couponCode = null): CheckoutQuote
    {
        $cart = $this->accountCart->handle($user, $store)->stores[0]
            ?? throw new ApiException(ErrorCode::CartEmpty, 'Your cart has no available items from this store.');

        $subtotalCents = $cart->subtotalCents();
        $couponCheck = $couponCode === null
            ? null
            : $this->checkCouponEligibility->handle($user, $store, $couponCode, $subtotalCents);
        $totals = $this->computeOrderTotals->handle($subtotalCents, $couponCheck?->appliedCoupon()?->discount());

        return new CheckoutQuote($cart, $totals, $couponCheck);
    }
}
