<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Coupons\Actions\BuildCouponExample;
use App\Domain\Coupons\Actions\DeleteOrDeactivateCoupon;
use App\Domain\Coupons\Actions\SaveCoupon;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Coupons\Queries\ListVendorCoupons;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\CouponExampleRequest;
use App\Http\Requests\Vendor\CouponIndexRequest;
use App\Http\Requests\Vendor\StoreCouponRequest;
use App\Http\Requests\Vendor\UpdateCouponRequest;
use App\Http\Resources\CouponDetailResource;
use App\Http\Resources\CouponExampleResource;
use App\Http\Resources\CouponLastUseResource;
use App\Http\Resources\CouponPreviewResource;
use App\Http\Resources\CouponResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * The coupons of the signed-in seller's store (US-CPN-01). Another store's coupon is not found.
 */
#[Group('Vendor', weight: 3)]
class CouponController extends Controller
{
    public function index(CouponIndexRequest $request, Store $store, ListVendorCoupons $listVendorCoupons): AnonymousResourceCollection
    {
        $now = Coupon::clock();
        $coupons = $listVendorCoupons->coupons($store, $request->filters(), $now)
            ->paginate($request->perPage())
            ->withQueryString()
            ->through(fn (Coupon $coupon) => CouponResource::make($coupon, $now));
        $counts = $listVendorCoupons->counts($store, $now);
        $newestActive = $listVendorCoupons->newestActive($store, $now);
        $lastUse = $listVendorCoupons->lastUse($store);
        $preview = $listVendorCoupons->preview($store, $lastUse, $newestActive);

        return CouponResource::collection($coupons)->additional(['meta' => [
            'counts' => $counts,
            'total_all' => array_sum($counts),
            'now' => $now->toIso8601String(),
            'newest_active' => $newestActive === null ? null : CouponResource::make($newestActive, $now),
            'last_use' => $lastUse === null ? null : CouponLastUseResource::make($lastUse, $now),
            'preview' => $preview === null ? null : CouponPreviewResource::make($preview, $now),
        ]]);
    }

    public function store(StoreCouponRequest $request, Store $store, SaveCoupon $saveCoupon): JsonResponse
    {
        $coupon = $saveCoupon->create($store, $request->couponAttributes());

        return CouponResource::make($coupon, Coupon::clock())->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(int $coupon, Store $store): CouponDetailResource
    {
        $model = $this->ownCoupon($store, $coupon, 'view');
        $lastOrder = $model->holdingOrders()->sorted()->first();

        return new CouponDetailResource($model, Coupon::clock(), $lastOrder?->created_at);
    }

    public function update(UpdateCouponRequest $request, Store $store, SaveCoupon $saveCoupon): CouponResource
    {
        $coupon = $request->coupon();
        Gate::authorize('update', [$coupon, $store]);

        return CouponResource::make($saveCoupon->update($coupon, $request->couponAttributes()), Coupon::clock());
    }

    /**
     * `204` when the coupon is gone; `200` with it when an order points to it and it was turned off.
     */
    public function destroy(int $coupon, Store $store, DeleteOrDeactivateCoupon $deleteOrDeactivateCoupon): CouponResource|Response
    {
        $turnedOff = $deleteOrDeactivateCoupon->handle($this->ownCoupon($store, $coupon, 'delete'));

        return $turnedOff === null ? response()->noContent() : CouponResource::make($turnedOff, Coupon::clock());
    }

    public function example(CouponExampleRequest $request, Store $store, BuildCouponExample $buildCouponExample): CouponExampleResource
    {
        $couponId = $request->couponId();
        $coupon = $couponId === null ? null : $this->ownCoupon($store, $couponId, 'view');

        return new CouponExampleResource(
            $buildCouponExample->handle($store, $request->discount(), $request->minSubtotalCents(), $coupon),
        );
    }

    private function ownCoupon(Store $store, int $couponId, string $ability): Coupon
    {
        $coupon = $store->coupons()->findOrFail($couponId);
        Gate::authorize($ability, [$coupon, $store]);

        return $coupon;
    }
}
