<?php

namespace App\Domain\Catalog\Support;

/**
 * Input limits that keep catalog values inside their columns (data-model.md `ProductVariant`,
 * `InventoryMovement`): `sku` varchar(64), `options_signature` varchar(255), `on_hand` and the
 * movement deltas integer, `price_cents` bigint.
 *
 * The product limits are the ones data-model.md §Product states: at most 3 option names across the
 * active variants of a product, 50 active variants and 8 images. An active product needs no image.
 */
final class CatalogLimits
{
    public const int MAX_SKU_LENGTH = 64;

    public const int MAX_STOCK = 1_000_000;

    public const int MAX_PRICE_CENTS = 100_000_000_00;

    /**
     * Option names (attribute keys) one product may use across all its active variants.
     */
    public const int MAX_OPTION_NAMES = 3;

    public const int MAX_VARIANTS = 50;

    public const int MAX_IMAGES = 8;

    public const int MAX_ATTRIBUTE_LENGTH = 50;

    public const int MAX_SIGNATURE_LENGTH = 255;
}
