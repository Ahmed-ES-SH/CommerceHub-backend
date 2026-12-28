<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Catalog\Queries\FindPublicStore;
use App\Domain\Checkout\Actions\QuoteCheckout;
use App\Domain\Checkout\Actions\StartCheckout;
use App\Domain\Coupons\Support\CouponCode;
use App\Http\Controllers\Controller;
use App\Http\Requests\Checkout\StartCheckoutRequest;
use App\Http\Resources\CheckoutQuoteResource;
use App\Http\Resources\StartedCheckoutResource;
use App\Support\EmailLocale;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Checkout of one store's cart (US-CHK-01, US-CHK-02).
 */
#[Group('Customer', weight: 2)]
class CheckoutController extends Controller
{
    public function quote(Request $request, string $storeSlug, FindPublicStore $findPublicStore, QuoteCheckout $quoteCheckout): CheckoutQuoteResource
    {
        $store = $findPublicStore->handle($storeSlug);

        $couponCode = CouponCode::read($request->query('coupon'));

        return new CheckoutQuoteResource($quoteCheckout->handle($request->user(), $store, $couponCode));
    }

    public function store(StartCheckoutRequest $request, string $storeSlug, FindPublicStore $findPublicStore, StartCheckout $startCheckout): JsonResponse
    {
        $store = $findPublicStore->handle($storeSlug);
        $checkout = $startCheckout->handle($request->user(), $store, $request->shippingAddress(), EmailLocale::of($request), $request->couponCode());

        return (new StartedCheckoutResource($checkout))
            ->response()
            ->setStatusCode($checkout->isReused ? 200 : 201);
    }
}
