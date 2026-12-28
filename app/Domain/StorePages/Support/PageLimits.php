<?php

namespace App\Domain\StorePages\Support;

/**
 * Limits of the landing page (data-model.md §StorePage).
 */
final class PageLimits
{
    /**
     * A store's page gets its newest active products up to this number, plus the picked ones.
     */
    public const int MAX_NEWEST_PRODUCTS = 200;

    public const int MAX_SECTIONS = 20;
}
