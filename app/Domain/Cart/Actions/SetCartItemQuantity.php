<?php

namespace App\Domain\Cart\Actions;

use App\Domain\Cart\Data\CartAdjustment;
use App\Domain\Cart\Data\CartGroups;
use App\Domain\Cart\Enums\CartAdjustmentType;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Cart\Queries\AccountCart;
use App\Domain\Cart\Queries\PriceCart;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Exceptions\InsufficientStock;
use App\Domain\Orders\Queries\PendingOrderQuantities;
use App\Domain\Stores\Exceptions\StoreUnavailable;
use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * Sets the quantity of one variant in the account cart, adding the line when it is missing
 * (US-CART-03). The quantity is capped at availability and the cap is reported.
 */
class SetCartItemQuantity
{
    public function __construct(
        private PriceCart $priceCart,
        private AccountCart $accountCart,
        private PendingOrderQuantities $pendingOrderQuantities,
    ) {}

    /**
     * @throws ApiException NOT_FOUND, STORE_UNAVAILABLE or INSUFFICIENT_STOCK
     */
    public function handle(User $user, int $variantId, int $quantity): CartGroups
    {
        $group = $this->priceCart->handle([$variantId => $quantity], $this->pendingOrderQuantities->handle($user))->stores[0]
            ?? throw new ApiException(ErrorCode::NotFound, 'The requested item was not found.');

        if (! $group->store->canSell()) {
            throw new StoreUnavailable($group->store);
        }

        $line = $group->lines[0];
        $allowedQuantity = $line->allowedQuantity();

        if ($allowedQuantity === 0) {
            throw new InsufficientStock([$variantId]);
        }

        CartItem::query()->upsert(
            [['user_id' => $user->id, 'store_id' => $group->store->id, 'variant_id' => $variantId, 'quantity' => $allowedQuantity]],
            ['user_id', 'variant_id'],
            ['quantity'],
        );

        $adjustments = $allowedQuantity === $quantity
            ? []
            : [new CartAdjustment($variantId, $line->variant->product->publicName(), CartAdjustmentType::QuantityReduced, $quantity, $allowedQuantity)];

        return $this->accountCart->handle($user)->withEarlierAdjustments($adjustments);
    }
}
