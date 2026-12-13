<?php

namespace App\Domain\Checkout\Actions;

use App\Domain\Cart\Queries\AccountCart;
use App\Domain\Checkout\Data\CheckoutQuote;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * Prices one store's part of the account cart. StartCheckout builds the order from the same quote,
 * so the charged total is the one shown (SC-008).
 */
class QuoteCheckout
{
    public function __construct(
        private AccountCart $accountCart,
        private ComputeOrderTotals $computeOrderTotals,
    ) {}

    /**
     * @throws ApiException CART_EMPTY
     */
    public function handle(User $user, Store $store): CheckoutQuote
    {
        $cart = $this->accountCart->handle($user, $store)->stores[0]
            ?? throw new ApiException(ErrorCode::CartEmpty, 'Your cart has no available items from this store.');

        return new CheckoutQuote($cart, $this->computeOrderTotals->handle($cart->subtotalCents()));
    }
}
