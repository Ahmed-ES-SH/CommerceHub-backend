<?php

use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Http\Resources\OrderShareResource;
use Illuminate\Http\Request;

/*
 * The money fields of the seller's and the admin's order (contracts/vendor.md `VendorOrder`), read
 * from the ledger and the stock movements.
 */

function shareOf(Order $order): array
{
    return (new OrderShareResource($order->load(Order::shareRelations())))->resolve(new Request);
}

it('reads the credit, the debit and the first restock of a cancelled order', function () {
    $order = Order::factory()->paid()->create(['discount_cents' => 1000, 'grand_total_cents' => 11900]);
    VendorLedgerEntry::factory()->saleCredit($order)->create(['amount_cents' => 11400, 'available_at' => '2026-03-08 10:00:00']);
    VendorLedgerEntry::factory()->refundDebit($order)->create(['amount_cents' => -11400, 'created_at' => '2026-03-02 11:00:00']);
    $item = OrderItem::factory()->for($order)->create();

    $movements = InventoryMovement::factory()->state(['variant_id' => $item->variant_id, 'order_id' => $order->id]);
    $movements->create(['type' => InventoryMovementType::Commit, 'on_hand_delta' => -1, 'reserved_delta' => -1, 'created_at' => '2026-03-01 10:00:00']);
    $movements->create(['type' => InventoryMovementType::Restock, 'on_hand_delta' => 1, 'created_at' => '2026-03-02 11:00:01']);

    expect(shareOf($order))->toBe([
        'platform_fee_cents' => 500,
        'fee_base_cents' => 9000,
        'vendor_share_cents' => 11400,
        'available_at' => '2026-03-08T10:00:00+00:00',
        'reversed_share_cents' => 11400,
        'reversed_at' => '2026-03-02T11:00:00+00:00',
        'restocked_at' => '2026-03-02T11:00:01+00:00',
    ]);
});

it('sends null dates and no reversal for an order that was never credited', function () {
    expect(shareOf(Order::factory()->create()))->toMatchArray([
        'vendor_share_cents' => 12400,
        'available_at' => null,
        'reversed_share_cents' => null,
        'reversed_at' => null,
        'restocked_at' => null,
    ]);
});
