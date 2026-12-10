<?php

namespace App\Domain\Catalog\Enums;

/**
 * Home-page featuring state of a product (`data-model.md` `Product.featured_status`).
 */
enum FeaturedStatus: string
{
    case None = 'none';
    case Nominated = 'nominated';
    case Approved = 'approved';
    case Rejected = 'rejected';
}
