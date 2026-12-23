<?php

namespace App\Domain\Catalog\Enums;

/**
 * The orders the seller can ask the product list for (contracts/vendor.md §Product list).
 */
enum VendorProductSort: string
{
    case Name = 'name';
    case NameDesc = 'name-desc';
    case Price = 'price';
    case PriceDesc = 'price-desc';
    case Stock = 'stock';
    case StockDesc = 'stock-desc';
    case Status = 'status';
    case StatusDesc = 'status-desc';
}
