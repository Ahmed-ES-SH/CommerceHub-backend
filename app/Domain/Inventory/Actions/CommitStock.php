<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\StockLedger;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use Illuminate\Support\Facades\DB;

/**
 * Turns an order's live reservation into a sale once payment is confirmed: `on_hand`
 * and `reserved` both drop by the quantity (FR-026, spec §9.2).
 * A repeat call for the same order changes nothing.
 */
class CommitStock
{
    public function __construct(private StockLedger $stockLedger) {}

    /**
     * @param  int|null  $actorId  ignored for `system` and `stripe` actors
     */
    public function handle(Order $order, OrderActorType $actorType = OrderActorType::Stripe, ?int $actorId = null): void
    {
        DB::transaction(fn () => $this->stockLedger->moveOrder($order, InventoryMovementType::Commit, $actorType, $actorId));
    }
}
