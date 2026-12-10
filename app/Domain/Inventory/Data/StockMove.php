<?php

namespace App\Domain\Inventory\Data;

use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Orders\Enums\OrderActorType;

/**
 * One change to a variant's `on_hand` / `reserved`, as recorded in `inventory_movements`
 * (data-model.md §InventoryMovement). `orderId` is null only for an adjustment.
 */
final readonly class StockMove
{
    public function __construct(
        public int $storeId,
        public int $variantId,
        public ?int $orderId,
        public InventoryMovementType $type,
        public int $onHandDelta,
        public int $reservedDelta,
        public OrderActorType $actorType,
        public ?int $actorId = null,
        public ?string $note = null,
    ) {}
}
