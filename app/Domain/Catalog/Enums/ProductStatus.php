<?php

namespace App\Domain\Catalog\Enums;

/**
 * Product lifecycle (`data-model.md` `Product.status`); `archived_at` is set exactly when archived.
 */
enum ProductStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Archived = 'archived';
}
