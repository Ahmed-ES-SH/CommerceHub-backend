<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Data\StockMove;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\StockLedger;
use App\Domain\Orders\Enums\OrderActorType;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * A vendor's stock change for one variant, with a note (US-CAT-03, `POST
 * /api/vendor/variants/{variantId}/stock-adjustments`). It may never take `on_hand` below the
 * stock already reserved by pending orders.
 */
class AdjustStock
{
    public function __construct(private StockLedger $stockLedger) {}

    /**
     * @throws ValidationException when the change would leave less stock than is reserved
     */
    public function handle(ProductVariant $variant, int $onHandDelta, string $note, User $vendor): void
    {
        if ($onHandDelta === 0) {
            throw new InvalidArgumentException('A stock adjustment must change on_hand.');
        }

        $move = new StockMove(
            $variant->store_id, $variant->id, null, InventoryMovementType::Adjustment,
            $onHandDelta, 0, OrderActorType::Vendor, $vendor->id, $note,
        );

        if (! DB::transaction(fn (): bool => $this->stockLedger->apply($move))) {
            throw ValidationException::withMessages([
                'delta' => 'This change would leave less stock on hand than is reserved by pending orders.',
            ]);
        }
    }
}
