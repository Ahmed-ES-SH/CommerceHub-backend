<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\StockLedger;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Puts a committed order's stock back on hand when the paid order is cancelled
 * (FR-026, spec §10.4).
 * A repeat call for the same order changes nothing.
 */
class RestockOrder
{
    public function __construct(private StockLedger $stockLedger) {}

    /**
     * @param  int|null  $actorId  ignored for `system` and `stripe` actors
     */
    public function handle(Order $order, OrderActorType $actorType = OrderActorType::System, ?int $actorId = null): void
    {
        DB::transaction(fn () => $this->stockLedger->moveOrder($order, InventoryMovementType::Restock, $actorType, $actorId));
    }
}
