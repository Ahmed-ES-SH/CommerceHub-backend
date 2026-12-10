<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\StockLedger;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Gives back an unpaid order's live reservation (expired, abandoned, suspended or
 * auto-refunded before commit) (FR-026, spec §9.2).
 * A repeat call for the same order changes nothing.
 */
class ReleaseStock
{
    public function __construct(private StockLedger $stockLedger) {}

    /**
     * @param  int|null  $actorId  ignored for `system` and `stripe` actors
     */
    public function handle(Order $order, OrderActorType $actorType = OrderActorType::System, ?int $actorId = null): void
    {
        DB::transaction(fn () => $this->stockLedger->moveOrder($order, InventoryMovementType::Release, $actorType, $actorId));
    }
}
