<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\OrderDetailResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

/**
 * The signed-in shopper's own orders (US-ORD-04).
 */
#[Group('Customer', weight: 2)]
class OrderController extends Controller
{
    public function show(Request $request, string $number): OrderDetailResource
    {
        $order = $request->user()->orders()
            ->where('number', $number)
            ->with([
                'store',
                'items' => fn (HasMany $items) => $items->orderBy('id'),
                'items.variant.product.images',
                'statusChanges' => fn (HasMany $changes) => $changes->orderBy('id'),
            ])
            ->firstOrFail();

        return new OrderDetailResource($order);
    }
}
