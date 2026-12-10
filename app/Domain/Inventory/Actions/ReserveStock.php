<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Exceptions\InsufficientStock;
use App\Domain\Inventory\StockLedger;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Reserves every line of a new order, or nothing: if any line is short, the whole
 * reservation rolls back (FR-026, spec §9.3).
 * A repeat call for the same order changes nothing.
 */
class ReserveStock
{
    public function __construct(private StockLedger $stockLedger) {}

    /**
     * @param  int|null  $actorId  ignored for `system` and `stripe` actors
     *
     * @throws InsufficientStock
     */
    public function handle(Order $order, OrderActorType $actorType = OrderActorType::Customer, ?int $actorId = null): void
    {
        DB::transaction(function () use ($order, $actorType, $actorId) {
            $shortVariantIds = $this->stockLedger->moveOrder($order, InventoryMovementType::Reserve, $actorType, $actorId);

            if ($shortVariantIds !== []) {
                throw new InsufficientStock($shortVariantIds);
            }
        });
    }
}
