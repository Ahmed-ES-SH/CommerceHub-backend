<?php

namespace App\Domain\Cart\Enums;

/**
 * Why a cart line is not what the shopper asked for (data-model.md §CartItem).
 */
enum CartAdjustmentType: string
{
    case QuantityReduced = 'quantity_reduced';
    case RemovedUnavailable = 'removed_unavailable';
    case RemovedStoreUnavailable = 'removed_store_unavailable';
}
