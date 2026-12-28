<?php

namespace App\Domain\Coupons\Queries;

use App\Domain\Coupons\Actions\BuildCouponExample;
use App\Domain\Coupons\Data\CouponFilters;
use App\Domain\Coupons\Data\CouponPreview;
use App\Domain\Coupons\Enums\CouponExampleKind;
use App\Domain\Coupons\Enums\CouponPreviewKind;
use App\Domain\Coupons\Enums\CouponSort;
use App\Domain\Coupons\Enums\CouponStatus;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * The seller's coupon list and what it says about all of the store's coupons
 * (contracts/vendor.md §Coupon list). Every query starts from the store.
 */
class ListVendorCoupons
{
    private const array ORDER_TOTAL_FIELDS = ['subtotal_cents', 'discount_cents', 'shipping_cents', 'tax_cents', 'grand_total_cents'];

    public function __construct(private BuildCouponExample $buildCouponExample) {}

    /**
     * The store's matching coupons in the order to list them. `%`, `_` and `\` in the search are
     * matched as written.
     *
     * @return Builder<Coupon>
     */
    public function coupons(Store $store, CouponFilters $filters, CarbonInterface $at): Builder
    {
        $coupons = Coupon::query()
            ->whereBelongsTo($store)
            ->when($filters->status, fn (Builder $query, CouponStatus $status) => $query->inStatus($status, $at))
            ->when($filters->search !== null, fn (Builder $query) => $query->where('code', 'ilike', Order::searchPattern($filters->search)));

        // A coupon without an end date comes last in both directions.
        match ($filters->sort) {
            CouponSort::Used => $coupons->orderBy('used_count'),
            CouponSort::UsedDesc => $coupons->orderByDesc('used_count'),
            CouponSort::Ends => $coupons->orderByRaw('expires_at ASC NULLS LAST'),
            CouponSort::EndsDesc => $coupons->orderByRaw('expires_at DESC NULLS LAST'),
            null => null,
        };

        return $coupons->newestFirst();
    }

    /**
     * All of the store's coupons by status, counted in one query.
     *
     * @return array<string, int>
     */
    public function counts(Store $store, CarbonInterface $at): array
    {
        $perStatus = [];

        foreach (CouponStatus::cases() as $status) {
            $perStatus["coupons as {$status->value}"] = fn (Builder $coupons) => $coupons->inStatus($status, $at);
        }

        $counted = Store::query()->whereKey($store->id)->withCount($perStatus)->sole();

        return collect(CouponStatus::cases())
            ->mapWithKeys(fn (CouponStatus $status) => [$status->value => (int) $counted->getAttribute($status->value)])
            ->all();
    }

    public function newestActive(Store $store, CarbonInterface $at): ?Coupon
    {
        return $store->coupons()->inStatus(CouponStatus::Active, $at)->newestFirst()->first();
    }

    /**
     * The newest order with a coupon of the store that didn't expire, with what the list says of it.
     */
    public function lastUse(Store $store): ?Order
    {
        return $store->orders()
            ->whereNotNull('coupon_id')
            ->whereNot('status', OrderStatus::Expired)
            ->with(['coupon', 'user', ...Order::itemRelations()])
            ->sorted()
            ->first();
    }

    /**
     * The last use as it was paid; before the first one, the newest active coupon (or the newest one)
     * on a cart made from the products. Null when the store has no coupons.
     *
     * @param  Order|null  $lastUse  as lastUse() gives it
     * @param  Coupon|null  $newestActive  as newestActive() gives it
     */
    public function preview(Store $store, ?Order $lastUse, ?Coupon $newestActive): ?CouponPreview
    {
        if ($lastUse !== null) {
            return new CouponPreview($lastUse->coupon, CouponPreviewKind::Order, totals: $lastUse->only(self::ORDER_TOTAL_FIELDS));
        }

        $coupon = $newestActive ?? $store->coupons()->newestFirst()->first();

        return $coupon === null ? null : $this->previewOnProducts($store, $coupon);
    }

    private function previewOnProducts(Store $store, Coupon $coupon): CouponPreview
    {
        $example = $this->buildCouponExample->fromProducts($store, $coupon->discount(), $coupon->min_subtotal_cents);

        return match ($example->kind) {
            CouponExampleKind::Cart => new CouponPreview($coupon, CouponPreviewKind::Example, totals: $example->with->amounts()),
            CouponExampleKind::NoProducts => new CouponPreview($coupon, CouponPreviewKind::NoProducts),
            CouponExampleKind::BelowMinimum => new CouponPreview($coupon, CouponPreviewKind::BelowMinimum, minSubtotalCents: $example->minSubtotalCents),
        };
    }
}
