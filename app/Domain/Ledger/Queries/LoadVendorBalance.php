<?php

namespace App\Domain\Ledger\Queries;

use App\Domain\Ledger\Data\BalanceSummary;
use App\Domain\Ledger\Data\VendorBalance;
use App\Domain\Ledger\Enums\LedgerEntryType;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * The seller's balance with what it is made of (contracts/vendor.md §Balance). The counted orders
 * come from the ledger, not from the order statuses.
 */
class LoadVendorBalance
{
    public function handle(Store $store): VendorBalance
    {
        $figures = $this->figures($store);
        $availableCents = (int) $figures->available_cents;

        return new VendorBalance(
            summary: new BalanceSummary(
                availableCents: $availableCents,
                pendingCents: (int) $figures->pending_cents,
                nextAvailableAt: $figures->next_available_at === null ? null : Carbon::parse($figures->next_available_at),
            ),
            customersPaidCents: (int) $figures->customers_paid_cents,
            ordersCount: (int) $figures->orders_count,
            platformFeeCents: (int) $figures->platform_fee_cents,
            paidOutCents: (int) $figures->paid_out_cents,
            payoutsCount: (int) $figures->payouts_count,
            releaseDays: json_decode($figures->release_days, true),
            owedRefunds: $availableCents < 0 ? $this->refundsBehindDebt($store, -$availableCents) : new Collection,
        );
    }

    /**
     * Everything but the owed refunds, in one statement so the numbers always add up. The clock is
     * the application's, as in StoreBalance, and is bound once.
     */
    private function figures(Store $store): stdClass
    {
        return DB::selectOne(<<<'SQL'
            WITH entries AS (
                SELECT type, amount_cents, order_id, available_at, available_at > ? AS is_held
                FROM vendor_ledger_entries
                WHERE store_id = ?
            ),
            balance AS (
                SELECT COALESCE(SUM(amount_cents) FILTER (WHERE NOT is_held), 0)::bigint AS available_cents,
                       COALESCE(SUM(amount_cents) FILTER (WHERE is_held), 0)::bigint AS pending_cents,
                       MIN(available_at) FILTER (WHERE is_held) AS next_available_at
                FROM entries
            ),
            counted_orders AS (
                SELECT order_id
                FROM entries
                WHERE order_id IS NOT NULL
                GROUP BY order_id
                HAVING NOT bool_or(type = 'refund_debit')
            ),
            sales AS (
                SELECT COUNT(*) AS orders_count,
                       COALESCE(SUM(orders.grand_total_cents), 0)::bigint AS customers_paid_cents,
                       COALESCE(SUM(orders.platform_fee_cents), 0)::bigint AS platform_fee_cents
                FROM counted_orders
                JOIN orders ON orders.id = counted_orders.order_id
            ),
            paid_out AS (
                SELECT COUNT(*) AS payouts_count, COALESCE(SUM(amount_cents), 0)::bigint AS paid_out_cents
                FROM vendor_payouts
                WHERE store_id = ?
            ),
            release_days AS (
                SELECT (available_at AT TIME ZONE 'UTC')::date AS date, SUM(amount_cents)::bigint AS amount_cents
                FROM entries
                WHERE is_held
                GROUP BY 1
                HAVING SUM(amount_cents) <> 0
                ORDER BY 1
                LIMIT 3
            )
            SELECT balance.*, sales.*, paid_out.*,
                   (SELECT COALESCE(json_agg(release_days ORDER BY date), '[]') FROM release_days) AS release_days
            FROM balance, sales, paid_out
            SQL, [now(), $store->id, $store->id]);
    }

    /**
     * The newest refunds taken from available money, as many as it takes to cover the debt; older
     * ones were paid off by later sales. A refund dated like its sale credit was taken from pending.
     *
     * @return Collection<int, VendorLedgerEntry> each with its `order_number`
     */
    private function refundsBehindDebt(Store $store, int $debtCents): Collection
    {
        $refunds = VendorLedgerEntry::query()
            ->from('vendor_ledger_entries as refunds')
            ->join('vendor_ledger_entries as credits', fn (JoinClause $join) => $join
                ->on('credits.order_id', '=', 'refunds.order_id')
                ->where('credits.type', LedgerEntryType::SaleCredit))
            ->join('orders', 'orders.id', '=', 'refunds.order_id')
            ->where('refunds.store_id', $store->id)
            ->where('refunds.type', LedgerEntryType::RefundDebit)
            ->whereColumn('refunds.available_at', '>', 'credits.available_at')
            ->select(['refunds.id', 'refunds.amount_cents', 'refunds.created_at', 'orders.number as order_number'])
            // What the newer refunds cover: the running sum without this row's own (negative) amount.
            ->selectRaw('refunds.amount_cents - SUM(refunds.amount_cents) OVER (ORDER BY refunds.created_at DESC, refunds.id DESC) AS covered_before_cents');

        return VendorLedgerEntry::query()
            ->fromSub($refunds, 'owed')
            ->where('covered_before_cents', '<', $debtCents)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
    }
}
