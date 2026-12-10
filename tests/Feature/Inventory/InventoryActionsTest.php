<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Inventory\Actions\CommitStock;
use App\Domain\Inventory\Actions\ReleaseStock;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Inventory\Actions\RestockOrder;
use App\Domain\Inventory\Exceptions\InsufficientStock;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Support\ErrorCode;
use Illuminate\Validation\ValidationException;

/*
 * Inventory actions (FR-026, research R9): the only writers of on_hand/reserved, exactly once per
 * (order, variant, type), every change recorded with the resulting counts.
 */

/**
 * A pending order with one line per [on_hand, quantity] pair, each on its own variant.
 *
 * @param  list<array{int, int}>  $lines
 */
function orderWithLines(array $lines): Order
{
    $order = Order::factory()->pendingPayment()->create();

    foreach ($lines as [$onHand, $quantity]) {
        $variant = ProductVariant::factory()
            ->for(Product::factory()->state(['store_id' => $order->store_id]))
            ->withStock($onHand)
            ->create();
        OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => $quantity]);
    }

    return $order;
}

/**
 * @return list<array{int, int}> [on_hand, reserved] of each order line's variant, by variant id
 */
function stockOf(Order $order): array
{
    return ProductVariant::query()
        ->whereIn('id', $order->items()->pluck('variant_id'))
        ->orderBy('id')
        ->get()
        ->map(fn (ProductVariant $variant) => [$variant->on_hand, $variant->reserved])
        ->all();
}

/**
 * @return list<array{string, int, int, int, int}> type, on_hand_delta, reserved_delta, on_hand_after, reserved_after
 */
function movementsOf(Order $order): array
{
    return InventoryMovement::query()
        ->where('order_id', $order->id)
        ->orderBy('id')
        ->get()
        ->map(fn (InventoryMovement $movement) => [
            $movement->type->value, $movement->on_hand_delta, $movement->reserved_delta,
            $movement->on_hand_after, $movement->reserved_after,
        ])
        ->all();
}

describe('FR-026 ReserveStock', function () {
    it('reserves every line and records a reserve movement with the resulting counts', function () {
        $order = orderWithLines([[5, 2], [3, 3]]);

        app(ReserveStock::class)->handle($order);

        expect(stockOf($order))->toBe([[5, 2], [3, 3]])
            ->and(movementsOf($order))->toBe([
                ['reserve', 0, 2, 5, 2],
                ['reserve', 0, 3, 3, 3],
            ]);
    });

    it('reserves nothing when any line is short and names every short variant', function () {
        $order = orderWithLines([[5, 2], [1, 2], [0, 1]]);
        $shortVariantIds = $order->items()->orderBy('variant_id')->pluck('variant_id')->slice(1)->values()->all();

        $error = null;
        try {
            app(ReserveStock::class)->handle($order);
        } catch (InsufficientStock $exception) {
            $error = $exception;
        }

        expect($error)
            ->errorCode->toBe(ErrorCode::InsufficientStock)
            ->details->toBe(['variant_ids' => $shortVariantIds])
            ->and(stockOf($order))->toBe([[5, 0], [1, 0], [0, 0]])
            ->and(movementsOf($order))->toBe([]);
    });

    it('takes the lines in variant_id order whatever order they were added in', function () {
        $order = Order::factory()->pendingPayment()->create();
        $variants = collect(range(1, 3))->map(fn () => ProductVariant::factory()
            ->for(Product::factory()->state(['store_id' => $order->store_id]))
            ->withStock(5)
            ->create());
        foreach ($variants->reverse() as $variant) {
            OrderItem::factory()->for($order)->create(['variant_id' => $variant->id]);
        }

        app(ReserveStock::class)->handle($order);

        expect(InventoryMovement::query()->orderBy('id')->pluck('variant_id')->all())
            ->toBe($variants->pluck('id')->all());
    });

    it('is a no-op the second time for the same order', function () {
        $order = orderWithLines([[5, 2]]);

        app(ReserveStock::class)->handle($order);
        app(ReserveStock::class)->handle($order);

        expect(stockOf($order))->toBe([[5, 2]])
            ->and(movementsOf($order))->toHaveCount(1);
    });
});

describe('FR-026 CommitStock, ReleaseStock and RestockOrder', function () {
    it('commits reserved stock once', function () {
        $order = orderWithLines([[5, 2]]);
        app(ReserveStock::class)->handle($order);

        app(CommitStock::class)->handle($order);
        app(CommitStock::class)->handle($order);

        expect(stockOf($order))->toBe([[3, 0]])
            ->and(movementsOf($order))->toBe([
                ['reserve', 0, 2, 5, 2],
                ['commit', -2, -2, 3, 0],
            ]);
    });

    it('releases reserved stock once', function () {
        $order = orderWithLines([[5, 2]]);
        app(ReserveStock::class)->handle($order);

        app(ReleaseStock::class)->handle($order);
        app(ReleaseStock::class)->handle($order);

        expect(stockOf($order))->toBe([[5, 0]])
            ->and(movementsOf($order))->toBe([
                ['reserve', 0, 2, 5, 2],
                ['release', 0, -2, 5, 0],
            ]);
    });

    it('never commits a released reservation or releases a committed one', function () {
        $released = orderWithLines([[5, 2]]);
        app(ReserveStock::class)->handle($released);
        app(ReleaseStock::class)->handle($released);
        $committed = orderWithLines([[5, 2]]);
        app(ReserveStock::class)->handle($committed);
        app(CommitStock::class)->handle($committed);

        app(CommitStock::class)->handle($released);
        app(ReleaseStock::class)->handle($committed);

        expect(stockOf($released))->toBe([[5, 0]])
            ->and(stockOf($committed))->toBe([[3, 0]])
            ->and(movementsOf($released))->toHaveCount(2)
            ->and(movementsOf($committed))->toHaveCount(2);
    });

    it('restocks a committed order once and nothing that was never committed', function () {
        $order = orderWithLines([[5, 2]]);
        app(ReserveStock::class)->handle($order);
        app(CommitStock::class)->handle($order);
        $uncommitted = orderWithLines([[5, 2]]);
        app(ReserveStock::class)->handle($uncommitted);

        app(RestockOrder::class)->handle($order);
        app(RestockOrder::class)->handle($order);
        app(RestockOrder::class)->handle($uncommitted);

        expect(stockOf($order))->toBe([[5, 0]])
            ->and(movementsOf($order)[2])->toBe(['restock', 2, 0, 5, 0])
            ->and(stockOf($uncommitted))->toBe([[5, 2]]);
    });

    it('records stripe and system changes without an actor id', function () {
        $order = orderWithLines([[5, 1]]);
        app(ReserveStock::class)->handle($order);

        app(CommitStock::class)->handle($order);

        expect(InventoryMovement::query()->where('type', 'commit')->sole())
            ->actor_type->value->toBe('stripe')
            ->actor_id->toBeNull();
    });
});

describe('FR-026 AdjustStock', function () {
    it('changes on_hand and records an adjustment with its note and vendor', function () {
        $variant = ProductVariant::factory()->withStock(5)->create();
        $vendor = User::factory()->create();

        app(AdjustStock::class)->handle($variant, -2, 'Damaged in storage', $vendor);

        expect($variant->fresh())->on_hand->toBe(3)
            ->and(InventoryMovement::query()->sole())
            ->type->value->toBe('adjustment')
            ->order_id->toBeNull()
            ->on_hand_delta->toBe(-2)
            ->on_hand_after->toBe(3)
            ->reserved_after->toBe(0)
            ->note->toBe('Damaged in storage')
            ->actor_type->value->toBe('vendor')
            ->actor_id->toBe($vendor->id);
    });

    it('leaves on_hand unchanged when the movement row cannot be written', function () {
        $variant = ProductVariant::factory()->withStock(5)->create();
        InventoryMovement::creating(fn () => throw new RuntimeException('Movement insert failed.'));

        expect(fn () => app(AdjustStock::class)->handle($variant, -2, 'Damaged in storage', User::factory()->create()))
            ->toThrow(RuntimeException::class, 'Movement insert failed.');

        expect($variant->fresh()->on_hand)->toBe(5);
    });

    it('rejects an adjustment that would take on_hand below reserved', function () {
        $order = orderWithLines([[5, 3]]);
        app(ReserveStock::class)->handle($order);
        $variant = ProductVariant::query()->findOrFail($order->items()->value('variant_id'));

        expect(fn () => app(AdjustStock::class)->handle($variant, -3, 'Recount', User::factory()->create()))
            ->toThrow(ValidationException::class);

        expect(stockOf($order))->toBe([[5, 3]])
            ->and(InventoryMovement::query()->where('type', 'adjustment')->count())->toBe(0);
    });
});
