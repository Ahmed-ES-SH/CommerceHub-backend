<?php

namespace App\Http\Resources;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The money an order means to the platform and to its store, for the seller and the admin
 * (contracts/vendor.md `VendorOrder`). Load the order with `Order::shareRelations()`.
 *
 * @mixin Order
 */
class OrderShareResource extends JsonResource
{
    /**
     * @return array{platform_fee_cents: int, fee_base_cents: int, vendor_share_cents: int, available_at: ?string, reversed_share_cents: ?int, reversed_at: ?string, restocked_at: ?string}
     */
    public function toArray(Request $request): array
    {
        $credit = $this->ledgerEntries->firstWhere('type', LedgerEntryType::SaleCredit);
        $debit = $this->ledgerEntries->firstWhere('type', LedgerEntryType::RefundDebit);

        return [
            'platform_fee_cents' => $this->platform_fee_cents,
            'fee_base_cents' => $this->subtotal_cents - $this->discount_cents,
            'vendor_share_cents' => $this->grand_total_cents - $this->platform_fee_cents,
            'available_at' => $credit?->available_at->toIso8601String(),
            /**
             * Read from the ledger, not computed again: an order that was never credited has no debit.
             *
             * @var int|null
             */
            'reversed_share_cents' => $debit === null ? null : -$debit->amount_cents,
            'reversed_at' => $debit?->created_at->toIso8601String(),
            'restocked_at' => $this->restockMovements->first()?->created_at->toIso8601String(),
        ];
    }
}
