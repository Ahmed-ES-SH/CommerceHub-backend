<?php

namespace App\Domain\Catalog\Enums;

/**
 * The stock levels the seller can filter the product list by (contracts/vendor.md §Product list).
 */
enum VendorStockFilter: string
{
    case Low = 'low';
    case SoldOut = 'sold_out';
}
