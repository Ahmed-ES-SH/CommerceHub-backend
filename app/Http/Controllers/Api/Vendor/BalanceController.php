<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Ledger\Queries\ListVendorLedger;
use App\Domain\Ledger\Queries\LoadVendorBalance;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\LedgerIndexRequest;
use App\Http\Requests\Vendor\PayoutIndexRequest;
use App\Http\Resources\VendorBalanceResource;
use App\Http\Resources\VendorLedgerEntryResource;
use App\Http\Resources\VendorPayoutResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Read-only views of the authenticated vendor's balance, ledger and payouts (FR-010).
 */
#[Group('Vendor', weight: 3)]
class BalanceController extends Controller
{
    public function balance(Store $store, LoadVendorBalance $loadVendorBalance): VendorBalanceResource
    {
        return new VendorBalanceResource($loadVendorBalance->handle($store));
    }

    public function ledger(LedgerIndexRequest $request, Store $store, ListVendorLedger $listVendorLedger): AnonymousResourceCollection
    {
        $filters = $request->filters();
        $entries = $listVendorLedger->entries($store, $filters['type'], $filters['sort'])
            ->paginate($request->perPage())
            ->withQueryString();

        return VendorLedgerEntryResource::collection($entries)
            ->additional(['meta' => ['counts' => $listVendorLedger->counts($store)]]);
    }

    public function payouts(PayoutIndexRequest $request, Store $store): AnonymousResourceCollection
    {
        $payouts = $store->payouts()
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->paginate($request->perPage())
            ->withQueryString();

        return VendorPayoutResource::collection($payouts);
    }
}
