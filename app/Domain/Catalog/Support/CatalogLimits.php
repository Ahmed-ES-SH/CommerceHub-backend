<?php

namespace App\Domain\Catalog\Support;

/**
 * Input limits that keep catalog values inside their columns (data-model.md `ProductVariant`,
 * `InventoryMovement`): `sku` varchar(64), `options_signature` varchar(255), `on_hand` and the
 * movement deltas integer, `price_cents` bigint.
 */
final class CatalogLimits
{
    public const int MAX_SKU_LENGTH = 64;

    public const int MAX_STOCK = 1_000_000;

    public const int MAX_PRICE_CENTS = 100_000_000_00;

    public const int MAX_ATTRIBUTES = 10;

    public const int MAX_ATTRIBUTE_LENGTH = 50;

    public const int MAX_SIGNATURE_LENGTH = 255;
}
