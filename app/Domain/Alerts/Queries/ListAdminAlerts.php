<?php

namespace App\Domain\Alerts\Queries;

use App\Domain\Alerts\Enums\AdminAlertState;
use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The platform admin's alert list, and what it says about all alerts whatever is listed
 * (contracts/admin.md §Alert list).
 */
class ListAdminAlerts
{
    public function __construct(
        private OpenRefundAlerts $openRefundAlerts,
        private ResolvedRefundAlerts $resolvedRefundAlerts,
    ) {}

    /**
     * The matching alerts of one state, in the order to list them, with what a row shows. The open list
     * without a type or a store leaves out mostUrgent(), which the page shows on its own.
     *
     * @return Builder<AdminAlert>
     */
    public function alerts(AdminAlertState $state, ?AdminAlertType $type, ?string $storeSlug): Builder
    {
        $leavesOutMostUrgent = $state === AdminAlertState::Open && $type === null && $storeSlug === null;

        $alerts = $this->withRowDetails($this->inState($state))
            ->when($type !== null, fn (Builder $matching) => $matching->where('type', $type))
            ->when($storeSlug !== null, fn (Builder $matching) => $matching->whereRelation('store', 'slug', $storeSlug))
            ->when($leavesOutMostUrgent, fn (Builder $matching) => $matching
                ->whereNotIn('id', $this->openRefundAlerts->oldestFirst()->limit(1)->select('id')));

        $this->sort($alerts, $state);

        return $alerts;
    }

    /**
     * The longest waiting open `refund_failed` alert, or null without one.
     */
    public function mostUrgent(): ?AdminAlert
    {
        return $this->withRowDetails($this->openRefundAlerts->oldestFirst())->first();
    }

    public function openCount(): int
    {
        return $this->inState(AdminAlertState::Open)->count();
    }

    /**
     * @return array{open: int, resolved: int}
     */
    public function counts(): array
    {
        return [
            'open' => $this->openCount(),
            'resolved' => $this->inState(AdminAlertState::Resolved)->count(),
        ];
    }

    /**
     * How many alerts of the state have each type, all types included.
     *
     * @return array<string, int>
     */
    public function typeCounts(AdminAlertState $state): array
    {
        $totals = $this->inState($state)
            ->toBase()
            ->selectRaw('type, COUNT(*) AS total')
            ->groupBy('type')
            ->pluck('total', 'type');

        $counts = [];

        foreach (AdminAlertType::cases() as $type) {
            $counts[$type->value] = (int) $totals->get($type->value, 0);
        }

        return $counts;
    }

    /**
     * The stores with an alert of the state, A to Z.
     *
     * @return Collection<int, object{slug: string, name: string}>
     */
    public function filterStores(AdminAlertState $state): Collection
    {
        return Store::query()
            ->whereIn('id', $this->inState($state)->select('store_id'))
            ->orderBy('name')
            ->orderBy('id')
            ->toBase()
            ->get(['slug', 'name']);
    }

    /**
     * @return Builder<AdminAlert>
     */
    private function inState(AdminAlertState $state): Builder
    {
        return match ($state) {
            AdminAlertState::Open => AdminAlert::query()->whereNull('resolved_at'),
            AdminAlertState::Resolved => AdminAlert::query()->whereNotNull('resolved_at'),
        };
    }

    /**
     * Selects `is_refund_stopped` and loads the relations of AdminAlertRowResource.
     *
     * @param  Builder<AdminAlert>  $alerts
     * @return Builder<AdminAlert>
     */
    private function withRowDetails(Builder $alerts): Builder
    {
        return $alerts
            ->withExists(['order as is_refund_stopped' => $this->whereRefundStopped(...)])
            ->with(['order.user', 'order.statusChanges.paymentEvent', 'store', 'resolver']);
    }

    /**
     * Resolved alerts come newest resolved first, open ones that need action first and then newest.
     * The id breaks ties, so an alert never shows on two pages.
     *
     * @param  Builder<AdminAlert>  $alerts
     */
    private function sort(Builder $alerts, AdminAlertState $state): void
    {
        if ($state === AdminAlertState::Resolved) {
            $alerts->latest('resolved_at');
        } else {
            $needingAction = $this->needingAction()->select('id');
            // `false` sorts before `true`, so descending puts the alerts that need action first.
            $alerts->orderByRaw("admin_alerts.id IN ({$needingAction->toSql()}) DESC", $needingAction->getBindings())
                ->latest();
        }

        $alerts->orderByDesc('id');
    }

    /**
     * The alerts that somebody still has to act on while they are open (data-model.md §AdminAlert).
     *
     * @return Builder<AdminAlert>
     */
    private function needingAction(): Builder
    {
        return AdminAlert::query()->where(fn (Builder $alerts) => $alerts
            ->whereIn('type', [AdminAlertType::RefundFailed, AdminAlertType::WebhookProcessingFailed])
            // The other types are automatic refunds, which always have an order.
            ->orWhereHas('order', fn (Builder $orders) => $orders
                ->whereNotIn('payment_status', [PaymentStatus::Refunded, PaymentStatus::RefundPending]))
            ->orWhereHas('order', $this->whereRefundStopped(...)));
    }

    /**
     * A refund is stopped when it is still pending although a resolved `refund_failed` alert ended the
     * requests for it.
     *
     * @param  Builder<Order>  $orders
     */
    private function whereRefundStopped(Builder $orders): void
    {
        $orders->where('payment_status', PaymentStatus::RefundPending)
            ->whereExists($this->resolvedRefundAlerts->alerts()->whereColumn('admin_alerts.order_id', 'orders.id'));
    }
}
