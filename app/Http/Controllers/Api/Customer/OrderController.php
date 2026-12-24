<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Queries\ListCustomerOrders;
use App\Domain\Payments\Actions\CloseUnpaidOrder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\OrderIndexRequest;
use App\Http\Resources\OrderDetailResource;
use App\Http\Resources\OrderSummaryResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The signed-in shopper's own orders (US-ORD-03, US-ORD-04, US-CHK-04).
 */
#[Group('Customer', weight: 2)]
class OrderController extends Controller
{
    public function index(OrderIndexRequest $request, ListCustomerOrders $listCustomerOrders): AnonymousResourceCollection
    {
        $shopper = $request->user();
        $orders = $listCustomerOrders->orders($shopper, $request->search(), $request->group())
            ->paginate($request->perPage())
            ->withQueryString();

        return OrderSummaryResource::collection($orders)->additional(['meta' => [
            'counts' => $listCustomerOrders->counts($shopper, $request->search()),
            ...$listCustomerOrders->totals($shopper),
        ]]);
    }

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

    public function cancel(Request $request, string $number, CancelPaidOrder $cancelPaidOrder): OrderDetailResource
    {
        $order = $cancelPaidOrder->handle($this->ownOrder($request, $number), OrderActorType::Customer, $request->user()->id);

        return $this->detailOf($order);
    }

    private function ownOrder(Request $request, string $number): Order
    {
        return $request->user()->orders()->where('number', $number)->firstOrFail();
    }

    private function detailOf(Order $order): OrderDetailResource
    {
        return new OrderDetailResource($order->load(['store', ...Order::detailRelations()]));
    }
}
