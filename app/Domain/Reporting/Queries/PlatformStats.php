<?php

namespace App\Domain\Reporting\Queries;

use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Orders\Models\Order;
use App\Domain\Reporting\Data\PlatformFigures;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The numbers of the admin's Overview (contracts/admin.md §Platform stats). The counted orders come
 * from the ledger, as in the seller's balance.
 */
class PlatformStats
{
    private const int TOP_STORES = 5;

    public function handle(): PlatformFigures
    {
        $totals = $this->totals();

        return new PlatformFigures(
            salesVolumeCents: (int) $totals->sales_volume_cents,
            commissionCents: (int) $totals->commission_cents,
            paidOutCents: (int) $totals->paid_out_cents,
            payoutCount: (int) $totals->payout_count,
            storeBalanceCents: (int) $totals->store_balance_cents,
            ordersTotal: (int) $totals->orders_total,
            activeStores: (int) $totals->active_stores,
            topStores: $this->topStores(),
        );
    }

    /**
     * Everything but the top stores, in one statement so that the sales are always the commission,
     * the payouts and the stores' balances together.
     */
    private function totals(): stdClass
    {
        return DB::query()
            ->fromSub($this->salesByStore(), 'sales')
            ->selectRaw('COALESCE(SUM(sales_volume_cents), 0)::bigint AS sales_volume_cents')
            ->selectRaw('COALESCE(SUM(commission_cents), 0)::bigint AS commission_cents')
            ->selectSub(VendorPayout::query()->selectRaw('COALESCE(SUM(amount_cents), 0)::bigint'), 'paid_out_cents')
            ->selectSub(VendorPayout::query()->selectRaw('COUNT(*)'), 'payout_count')
            ->selectSub(VendorLedgerEntry::query()->selectRaw('COALESCE(SUM(amount_cents), 0)::bigint'), 'store_balance_cents')
            ->selectSub(Order::query()->selectRaw('COUNT(*)'), 'orders_total')
            ->selectSub(Store::query()->where('status', StoreStatus::Active)->selectRaw('COUNT(*)'), 'active_stores')
            ->first();
    }

    /**
     * @return Collection<int, Store> each with `sales_volume_cents` and `commission_cents`
     */
    private function topStores(): Collection
    {
        return Store::query()
            ->joinSub($this->salesByStore(), 'sales', 'sales.store_id', '=', 'stores.id')
            ->select(['stores.*', 'sales.sales_volume_cents', 'sales.commission_cents'])
            ->withCasts(['sales_volume_cents' => 'integer', 'commission_cents' => 'integer'])
            ->orderByDesc('sales.sales_volume_cents')
            ->orderBy('stores.id')
            ->limit(self::TOP_STORES)
            ->get();
    }

    /**
     * Sales and commission of each store with a counted order: one with a sale credit and no refund
     * debit. The totals and the top stores both read this, so they can't count different orders.
     *
     * @return Builder<Order>
     */
    private function salesByStore(): Builder
    {
        $countedOrders = VendorLedgerEntry::query()
            ->select('order_id')
            ->whereNotNull('order_id')
            ->groupBy('order_id')
            ->havingRaw('NOT bool_or(type = ?)', [LedgerEntryType::RefundDebit->value]);

        return Order::query()
            ->joinSub($countedOrders, 'counted_orders', 'counted_orders.order_id', '=', 'orders.id')
            ->groupBy('orders.store_id')
            ->select('orders.store_id')
            ->selectRaw('SUM(orders.grand_total_cents)::bigint AS sales_volume_cents')
            ->selectRaw('SUM(orders.platform_fee_cents)::bigint AS commission_cents');
    }
}
