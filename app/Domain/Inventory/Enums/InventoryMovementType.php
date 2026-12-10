<?php

namespace App\Domain\Inventory\Enums;

/**
 * Kind of stock movement (data-model.md §InventoryMovement); only `adjustment` has no order.
 */
enum InventoryMovementType: string
{
    case Adjustment = 'adjustment';
    case Reserve = 'reserve';
    case Release = 'release';
    case Commit = 'commit';
    case Restock = 'restock';
}
