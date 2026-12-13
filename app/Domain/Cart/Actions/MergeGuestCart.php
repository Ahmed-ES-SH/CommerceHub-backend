<?php

namespace App\Domain\Cart\Actions;

use App\Domain\Cart\Data\CartAdjustment;
use App\Domain\Cart\Data\CartGroups;
use App\Domain\Cart\Data\CartLine;
use App\Domain\Cart\Data\CartStoreGroup;
use App\Domain\Cart\Enums\CartAdjustmentType;
use App\Domain\Cart\Models\CartItem;
use App\Domain\Cart\Queries\AccountCart;
use App\Domain\Cart\Queries\PriceCart;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Queries\PendingOrderQuantities;
use Illuminate\Support\Facades\DB;

/**
 * Adds a guest cart to the account cart at login (FR-021, spec §7.2): quantities of the same
 * variant are summed and capped, lines that cannot be bought are dropped, and each change is
 * reported as an adjustment.
 */
class MergeGuestCart
{
    public function __construct(
        private PriceCart $priceCart,
        private AccountCart $accountCart,
        private PendingOrderQuantities $pendingOrderQuantities,
    ) {}

    /**
     * @param  array<int, int>  $guestQuantities  variant id => quantity
     */
    public function handle(User $user, array $guestQuantities): CartGroups
    {
        $adjustments = DB::transaction(function () use ($user, $guestQuantities): array {
            // Two tabs merging at once would both read the old quantities; the user row serialises them.
            User::query()->whereKey($user->id)->lockForUpdate()->sole(['id']);

            return $this->store($user, $this->priceCart->handle(
                $this->addAccountQuantities($user, $guestQuantities),
                $this->pendingOrderQuantities->handle($user),
            ));
        });

        return $this->accountCart->handle($user)->withEarlierAdjustments($adjustments);
    }

    /**
     * @param  array<int, int>  $guestQuantities
     * @return array<int, int>
     */
    private function addAccountQuantities(User $user, array $guestQuantities): array
    {
        $accountQuantities = $user->cartItems()
            ->whereIn('variant_id', array_keys($guestQuantities))
            ->pluck('quantity', 'variant_id');

        foreach ($guestQuantities as $variantId => $quantity) {
            $guestQuantities[$variantId] = $quantity + $accountQuantities->get($variantId, 0);
        }

        return $guestQuantities;
    }

    /**
     * Writes the merged lines and deletes the dropped ones.
     *
     * @return list<CartAdjustment>
     */
    private function store(User $user, CartGroups $merged): array
    {
        $adjustments = $merged->adjustments;
        $rows = [];

        foreach ($merged->stores as $group) {
            foreach ($group->lines as $line) {
                $adjustment = $this->adjustmentFor($group, $line);

                if ($adjustment !== null) {
                    $adjustments[] = $adjustment;
                }

                $keptQuantity = $adjustment === null ? $line->quantity : $adjustment->toQuantity;

                if ($keptQuantity > 0) {
                    $rows[] = ['user_id' => $user->id, 'store_id' => $group->store->id, 'variant_id' => $line->variant->id, 'quantity' => $keptQuantity];
                }
            }
        }

        $droppedVariantIds = collect($adjustments)->where('toQuantity', 0)->pluck('variantId');
        $user->cartItems()->whereIn('variant_id', $droppedVariantIds)->delete();
        CartItem::query()->upsert($rows, ['user_id', 'variant_id'], ['quantity']);

        return $adjustments;
    }

    private function adjustmentFor(CartStoreGroup $group, CartLine $line): ?CartAdjustment
    {
        if (! $group->store->canSell()) {
            return new CartAdjustment($line->variant->id, CartAdjustmentType::RemovedStoreUnavailable, $line->quantity);
        }

        $allowedQuantity = $line->allowedQuantity();

        return match (true) {
            $allowedQuantity === $line->quantity => null,
            $allowedQuantity === 0 => new CartAdjustment($line->variant->id, CartAdjustmentType::RemovedUnavailable, $line->quantity),
            default => new CartAdjustment($line->variant->id, CartAdjustmentType::QuantityReduced, $line->quantity, $allowedQuantity),
        };
    }
}
