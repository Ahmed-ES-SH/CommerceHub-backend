<?php

namespace App\Domain\Cart\Queries;

use App\Domain\Cart\Data\CartGroups;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Queries\PendingOrderQuantities;
use App\Domain\Stores\Models\Store;

/**
 * The signed-in shopper's database cart, priced live: the whole cart or one store's part.
 */
class AccountCart
{
    public function __construct(
        private PriceCart $priceCart,
        private PendingOrderQuantities $pendingOrderQuantities,
    ) {}

    public function handle(User $user, ?Store $store = null): CartGroups
    {
        $quantities = $user->cartItems()
            ->when($store, fn ($query, Store $store) => $query->where('store_id', $store->id))
            ->orderBy('id')
            ->pluck('quantity', 'variant_id')
            ->all();

        return $this->priceCart->handle($quantities, $this->pendingOrderQuantities->handle($user));
    }
}
