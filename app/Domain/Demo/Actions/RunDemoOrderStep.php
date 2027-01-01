<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use Carbon\CarbonImmutable;
use Closure;

/**
 * Runs one step of a sample order's life, then dates what it wrote to the moment it happened: the
 * domain actions that the steps use work in the present.
 */
class RunDemoOrderStep
{
    /**
     * The records a step writes, each with an `order_id` and a `created_at`.
     */
    private const array Records = [OrderItem::class, OrderStatusChange::class, InventoryMovement::class, VendorLedgerEntry::class];

    /**
     * @param  list<string>  $columns  the order's own columns for this moment
     */
    public function handle(Order $order, CarbonImmutable $at, Closure $step, array $columns = []): void
    {
        $lastIds = array_map(
            fn (string $record): int => (int) $record::query()->where('order_id', $order->id)->max('id'),
            self::Records,
        );

        $step();

        foreach (self::Records as $position => $record) {
            $record::query()->where('order_id', $order->id)->where('id', '>', $lastIds[$position])->update(['created_at' => $at]);
        }

        $order->refresh()->forceFill([...array_fill_keys($columns, $at), 'updated_at' => $at])->save();
    }
}
