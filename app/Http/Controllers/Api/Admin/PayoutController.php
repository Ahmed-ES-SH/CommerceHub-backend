<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Ledger\Actions\RecordVendorPayout;
use App\Domain\Ledger\Queries\ListAdminPayouts;
use App\Domain\Ledger\Queries\ListStoreBalances;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PayoutIndexRequest;
use App\Http\Requests\Admin\RecordPayoutRequest;
use App\Http\Resources\AdminOrderStoreResource;
use App\Http\Resources\AdminPayoutResource;
use App\Http\Resources\AdminStoreBalanceResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/** Shows platform admins what every store is owed and what has been paid out, and records payouts. */
#[Group('Admin', weight: 4)]
class PayoutController extends Controller
{
    public function balances(ListStoreBalances $listStoreBalances): AnonymousResourceCollection
    {
        $stores = $listStoreBalances->stores();

        return AdminStoreBalanceResource::collection($stores)
            ->additional(['meta' => ['totals' => $listStoreBalances->totals($stores)]]);
    }

    public function index(PayoutIndexRequest $request, ListAdminPayouts $listAdminPayouts): AnonymousResourceCollection
    {
        $payouts = $listAdminPayouts->payouts($request->storeSlug())
            ->paginate($request->perPage())
            ->withQueryString();
        $filterStore = $listAdminPayouts->filterStore($request->storeSlug());

        return AdminPayoutResource::collection($payouts)->additional(['meta' => [
            'filter_store' => $filterStore === null ? null : new AdminOrderStoreResource($filterStore),
        ]]);
    }

    public function store(RecordPayoutRequest $request, Store $store, RecordVendorPayout $recordVendorPayout): JsonResponse
    {
        $payout = $recordVendorPayout->handle($store, $request->newPayout(), $request->user());

        return (new AdminPayoutResource($payout->load(['store', 'paidBy'])))->response()->setStatusCode(Response::HTTP_CREATED);
    }
}
