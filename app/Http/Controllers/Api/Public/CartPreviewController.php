<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Cart\Queries\PriceCart;
use App\Http\Controllers\Controller;
use App\Http\Requests\Cart\CartLinesRequest;
use App\Http\Resources\CartGroupsResource;
use Dedoc\Scramble\Attributes\Group;

/**
 * Prices a guest cart without storing it (FR-020).
 */
#[Group('Public', weight: 1)]
class CartPreviewController extends Controller
{
    public function __invoke(CartLinesRequest $request, PriceCart $priceCart): CartGroupsResource
    {
        return new CartGroupsResource($priceCart->handle($request->quantities()));
    }
}
