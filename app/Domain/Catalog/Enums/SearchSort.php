<?php

namespace App\Domain\Catalog\Enums;

/**
 * The orders a shopper can ask the search for (contracts/public.md §Search).
 */
enum SearchSort: string
{
    case PriceAsc = 'price_asc';
    case PriceDesc = 'price_desc';
}
