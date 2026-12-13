<?php

namespace App\Domain\Cart\Actions;

use App\Domain\Cart\Data\CartGroups;
use App\Domain\Cart\Queries\AccountCart;
use App\Domain\Identity\Models\User;

/**
 * Removes one variant from the account cart; removing a missing line is not an error (US-CART-03).
 */
class RemoveCartItem
{
    public function __construct(private AccountCart $accountCart) {}

    public function handle(User $user, int $variantId): CartGroups
    {
        $user->cartItems()->where('variant_id', $variantId)->delete();

        return $this->accountCart->handle($user);
    }
}
