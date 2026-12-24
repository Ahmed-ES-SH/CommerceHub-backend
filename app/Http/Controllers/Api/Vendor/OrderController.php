<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Orders\Actions\AdvanceFulfillment;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Queries\ListVendorOrders;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\AdvanceFulfillmentRequest;
use App\Http\Requests\Vendor\OrderIndexRequest;
use App\Http\Resources\VendorOrderResource;
use App\Http\Resources\VendorOrderSummaryResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The orders of the signed-in seller's store (US-ORD-01, US-ORD-03). Another store's order number is
 * not found.
 */
#[Group('Vendor', weight: 3)]
class OrderController extends Controller
{
    public function __construct(private ListVendorOrders $listVendorOrders) {}

    public function index(OrderIndexRequest $request, Store $store): AnonymousResourceCollection
    {
        $orders = $this->listVendorOrders->orders($store, $request->user(), $request->filters())
            ->paginate($request->perPage())
            ->withQueryString();
        $next = $this->listVendorOrders->nextToPrepare($store);

        return VendorOrderSummaryResource::collection($orders)->additional(['meta' => [
            ...$this->listVendorOrders->counts($store),
            'next_to_prepare' => $next === null ? null : new VendorOrderSummaryResource($next),
        ]]);
    }

    public function show(string $number, Store $store): VendorOrderResource
    {
        return $this->detailOf($store, $this->ownOrder($store, $number));
    }

    public function advance(AdvanceFulfillmentRequest $request, string $number, Store $store, AdvanceFulfillment $advanceFulfillment): VendorOrderResource
    {
        $order = $advanceFulfillment->handle($this->ownOrder($store, $number), $request->step(), $request->user()->id);

        return $this->detailOf($store, $order);
    }

    public function cancel(Request $request, string $number, Store $store, CancelPaidOrder $cancelPaidOrder): VendorOrderResource
    {
        $order = $cancelPaidOrder->handle($this->ownOrder($store, $number), OrderActorType::Vendor, $request->user()->id);

        return $this->detailOf($store, $order);
    }

    private function ownOrder(Store $store, string $number): Order
    {
        return $store->orders()->where('number', $number)->firstOrFail();
    }

    private function detailOf(Store $store, Order $order): VendorOrderResource
    {
        $order->load([...Order::detailRelations(), ...Order::shareRelations()]);

        return new VendorOrderResource($order, $this->listVendorOrders->neighbours($store, $order));
    }
}
