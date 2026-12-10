<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Ledger\Queries\StoreBalance;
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
    public function balance(Store $store, StoreBalance $storeBalance): VendorBalanceResource
    {
        return new VendorBalanceResource($storeBalance->handle($store));
    }

    public function ledger(LedgerIndexRequest $request, Store $store): AnonymousResourceCollection
    {
        $entries = $store->ledgerEntries()
            ->with('order:id,store_id,number')
            ->when($request->validated('type'), fn ($query, string $type) => $query->where('type', $type))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($request->perPage())
            ->withQueryString();

        return VendorLedgerEntryResource::collection($entries);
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
