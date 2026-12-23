<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Actions\CloseUnpaidOrder;
use App\Http\Controllers\Controller;
use App\Http\Resources\OrderDetailResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

/**
 * The signed-in shopper's own orders (US-ORD-04, US-CHK-04).
 */
#[Group('Customer', weight: 2)]
class OrderController extends Controller
{
    public function show(Request $request, string $number): OrderDetailResource
    {
        return $this->detailOf($this->ownOrder($request, $number));
    }

    public function abandon(Request $request, string $number, CloseUnpaidOrder $closeUnpaidOrder): OrderDetailResource
    {
        $order = $closeUnpaidOrder->handle(
            $this->ownOrder($request, $number),
            OrderStatusReason::CustomerAbandoned,
            OrderActorType::Customer,
            $request->user()->id,
        );

        return $this->detailOf($order);
    }

    private function ownOrder(Request $request, string $number): Order
    {
        return $request->user()->orders()->where('number', $number)->firstOrFail();
    }

    private function detailOf(Order $order): OrderDetailResource
    {
        return new OrderDetailResource($order->load([
            'store',
            'items' => fn (HasMany $items) => $items->orderBy('id'),
            'items.variant.product.images',
            'statusChanges' => fn (HasMany $changes) => $changes->orderBy('id'),
        ]));
    }
}
