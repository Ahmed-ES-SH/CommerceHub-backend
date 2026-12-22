<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Cart\Actions\MergeGuestCart;
use App\Domain\Cart\Actions\RemoveCartItem;
use App\Domain\Cart\Actions\SetCartItemQuantity;
use App\Domain\Cart\Queries\AccountCart;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cart\MergeCartRequest;
use App\Http\Requests\Cart\SetCartItemRequest;
use App\Http\Resources\CartGroupsResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

/**
 * The signed-in shopper's cart across all stores (US-CART-02, US-CART-03).
 */
#[Group('Customer', weight: 2)]
class CartController extends Controller
{
    public function show(Request $request, AccountCart $accountCart): CartGroupsResource
    {
        return new CartGroupsResource($accountCart->handle($request->user()));
    }

    public function merge(MergeCartRequest $request, MergeGuestCart $mergeGuestCart): CartGroupsResource
    {
        return new CartGroupsResource($mergeGuestCart->handle($request->user(), $request->quantities(), $request->mergeId()));
    }

    public function update(SetCartItemRequest $request, int $variantId, SetCartItemQuantity $setCartItemQuantity): CartGroupsResource
    {
        return new CartGroupsResource($setCartItemQuantity->handle($request->user(), $variantId, $request->integer('quantity')));
    }

    public function destroy(Request $request, int $variantId, RemoveCartItem $removeCartItem): CartGroupsResource
    {
        return new CartGroupsResource($removeCartItem->handle($request->user(), $variantId));
    }
}
