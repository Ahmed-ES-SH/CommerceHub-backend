<?php

namespace App\Domain\Inventory;

use App\Domain\Inventory\Data\StockMove;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one place that writes `product_variants.on_hand` / `reserved`, always together with the
 * `inventory_movements` row that records it (FR-026, research R9). Used by the Inventory actions.
 *
 * Order-scoped moves lock the order row first, so two moves for the same order never interleave,
 * and then skip any line whose movement history rules the move out. That makes every order-scoped
 * move happen at most once per (order, variant, type); the `inventory_movements_exactly_once`
 * index backs it up in the database.
 */
class StockLedger
{
    /**
     * Applies an order-scoped move to each line of the order, in `variant_id` order so that
     * concurrent orders lock variants in the same order and cannot deadlock.
     *
     * @return list<int> variant ids that did not have enough available stock (reserve only)
     */
    public function moveOrder(Order $order, InventoryMovementType $type, OrderActorType $actorType, ?int $actorId = null): array
    {
        Order::query()->whereKey($order->id)->lockForUpdate()->sole(['id']);

        $earlierTypes = $this->movementTypesByVariant($order);
        $shortVariantIds = [];

        foreach ($this->linesOf($order) as $line) {
            if (! $this->isApplicable($type, $earlierTypes->get($line->variant_id, collect()))) {
                continue;
            }

            [$onHandDelta, $reservedDelta] = $this->deltas($type, $line->quantity);
            $move = new StockMove($line->store_id, $line->variant_id, $order->id, $type, $onHandDelta, $reservedDelta, $actorType, $actorId);

            if (! $this->apply($move)) {
                $shortVariantIds[] = $line->variant_id;
            }
        }

        return $shortVariantIds;
    }

    /**
     * Updates the variant only if the result keeps `reserved` within `0..on_hand` (for a reserve,
     * that means enough stock is available), then records the movement with the resulting
     * counts. Returns false, changing nothing, when the condition does not hold.
     */
    public function apply(StockMove $move): bool
    {
        $after = DB::selectOne(
            'UPDATE product_variants
                SET on_hand = on_hand + ?, reserved = reserved + ?, updated_at = now()
              WHERE id = ? AND store_id = ?
                AND reserved + ? >= 0
                AND on_hand + ? >= reserved + ?
          RETURNING on_hand, reserved',
            [
                $move->onHandDelta, $move->reservedDelta, $move->variantId, $move->storeId,
                $move->reservedDelta, $move->onHandDelta, $move->reservedDelta,
            ],
            useReadPdo: false,
        );

        if ($after === null) {
            return false;
        }

        $this->record($move, $after->on_hand, $after->reserved);

        return true;
    }

    private function record(StockMove $move, int $onHandAfter, int $reservedAfter): void
    {
        InventoryMovement::query()->create([
            'store_id' => $move->storeId,
            'variant_id' => $move->variantId,
            'order_id' => $move->orderId,
            'type' => $move->type,
            'on_hand_delta' => $move->onHandDelta,
            'reserved_delta' => $move->reservedDelta,
            'on_hand_after' => $onHandAfter,
            'reserved_after' => $reservedAfter,
            'actor_type' => $move->actorType,
            'actor_id' => $move->actorType->isAutomated() ? null : $move->actorId,
            'note' => $move->note,
        ]);
    }

    /**
     * Whether a line with these earlier movements can take this move: reserve once; commit or
     * release a live reservation (never both); restock only what was committed, once.
     *
     * @param  Collection<int, InventoryMovementType>  $earlierTypes
     */
    private function isApplicable(InventoryMovementType $type, Collection $earlierTypes): bool
    {
        $isReservationLive = $earlierTypes->contains(InventoryMovementType::Reserve)
            && ! $earlierTypes->contains(InventoryMovementType::Commit)
            && ! $earlierTypes->contains(InventoryMovementType::Release);

        return match ($type) {
            InventoryMovementType::Reserve => ! $earlierTypes->contains(InventoryMovementType::Reserve),
            InventoryMovementType::Commit, InventoryMovementType::Release => $isReservationLive,
            InventoryMovementType::Restock => $earlierTypes->contains(InventoryMovementType::Commit)
                && ! $earlierTypes->contains(InventoryMovementType::Restock),
            InventoryMovementType::Adjustment => false,
        };
    }

    /**
     * @return array{int, int} [on_hand delta, reserved delta] (data-model.md §InventoryMovement)
     */
    private function deltas(InventoryMovementType $type, int $quantity): array
    {
        return match ($type) {
            InventoryMovementType::Reserve => [0, $quantity],
            InventoryMovementType::Commit => [-$quantity, -$quantity],
            InventoryMovementType::Release => [0, -$quantity],
            InventoryMovementType::Restock => [$quantity, 0],
            InventoryMovementType::Adjustment => throw new LogicException('An adjustment is not an order-scoped move.'),
        };
    }

    /**
     * @return Collection<int, OrderItem>
     */
    private function linesOf(Order $order): Collection
    {
        return OrderItem::query()
            ->where('order_id', $order->id)
            ->orderBy('variant_id')
            ->get(['store_id', 'variant_id', 'quantity']);
    }

    /**
     * @return Collection<int, Collection<int, InventoryMovementType>>
     */
    private function movementTypesByVariant(Order $order): Collection
    {
        return InventoryMovement::query()
            ->where('order_id', $order->id)
            ->get(['variant_id', 'type'])
            ->groupBy('variant_id')
            ->map(fn (Collection $movements) => $movements->pluck('type'));
    }
}
