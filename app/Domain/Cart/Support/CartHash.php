<?php

namespace App\Domain\Cart\Support;

/**
 * Fingerprint of one store's cart (`orders.cart_hash`, research R19): the SHA-256 of the lines
 * sorted by variant as `variant_id:quantity` joined by `|`, then `|coupon:` and the upper-case
 * code. An equal hash means a pending order can be reused.
 */
final class CartHash
{
    /**
     * @param  array<int, int>  $quantities  variant id => quantity
     */
    public static function of(array $quantities, ?string $couponCode = null): string
    {
        ksort($quantities, SORT_NUMERIC);

        $lines = array_map(
            static fn (int $variantId, int $quantity): string => "{$variantId}:{$quantity}",
            array_keys($quantities),
            $quantities,
        );

        return hash('sha256', implode('|', [...$lines, 'coupon:'.mb_strtoupper((string) $couponCode)]));
    }
}
