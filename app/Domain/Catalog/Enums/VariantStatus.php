<?php

namespace App\Domain\Catalog\Enums;

/**
 * Whether a variant can still be sold (`data-model.md` `ProductVariant.status`).
 */
enum VariantStatus: string
{
    case Active = 'active';
    case Archived = 'archived';
}
