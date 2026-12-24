<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Queries\ListAdminOrders;
use App\Domain\Orders\Queries\LoadAdminOrder;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\OrderIndexRequest;
use App\Http\Resources\AdminOrderFailedRefundResource;
use App\Http\Resources\AdminOrderResource;
use App\Http\Resources\AdminOrderSummaryResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Lists, shows and cancels the orders of every store for platform admins. */
#[Group('Admin', weight: 4)]
class OrderController extends Controller
{
    public function index(OrderIndexRequest $request, ListAdminOrders $listAdminOrders): AnonymousResourceCollection
    {
        $orders = $listAdminOrders
            ->orders($request->user(), $request->search(), $request->filters(), $request->sort())
            ->paginate($request->perPage())
            ->withQueryString();
        $failedRefund = $listAdminOrders->oldestOpenRefundFailure();

        return AdminOrderSummaryResource::collection($orders)->additional(['meta' => [
            'all_count' => $listAdminOrders->allCount(),
            'filter_stores' => $listAdminOrders->filterStores(),
            'oldest_failed_refund' => $failedRefund === null ? null : new AdminOrderFailedRefundResource($failedRefund),
            'open_refund_failed_count' => $listAdminOrders->openRefundFailureCount(),
        ]]);
    }

    public function show(Order $order, LoadAdminOrder $loadAdminOrder): AdminOrderResource
    {
        return new AdminOrderResource($loadAdminOrder->handle($order));
    }

    public function cancel(Request $request, Order $order, CancelPaidOrder $cancelPaidOrder, LoadAdminOrder $loadAdminOrder): AdminOrderResource
    {
        $cancelled = $cancelPaidOrder->handle($order, OrderActorType::Admin, $request->user()->id);

        return new AdminOrderResource($loadAdminOrder->handle($cancelled));
    }
}
