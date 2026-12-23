<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Stores\Actions\DeleteStore;
use App\Domain\Stores\Actions\ResubmitStore;
use App\Domain\Stores\Actions\UpdateStoreDetails;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\DeleteStoreRequest;
use App\Http\Requests\Vendor\UpdateStoreRequest;
use App\Http\Resources\StoreStatusChangeResource;
use App\Http\Resources\VendorStoreResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/** Handles the authenticated vendor's store details, resubmission, deletion and status history. */
#[Group('Vendor', weight: 3)]
class StoreController extends Controller
{
    public function show(Store $store): VendorStoreResource
    {
        return new VendorStoreResource($store);
    }

    public function update(UpdateStoreRequest $request, Store $store, UpdateStoreDetails $updateStoreDetails): VendorStoreResource
    {
        Gate::authorize('update', $store);

        return new VendorStoreResource($updateStoreDetails->handle($store, $request->validated()));
    }

    public function destroy(DeleteStoreRequest $request, Store $store, DeleteStore $deleteStore): Response
    {
        Gate::authorize('delete', $store);

        $deleteStore->handle($store, $request->user(), $request->confirmedSlug());

        return response()->noContent();
    }

    public function resubmit(Store $store, ResubmitStore $resubmitStore, Request $request): VendorStoreResource
    {
        Gate::authorize('resubmit', $store);

        return new VendorStoreResource($resubmitStore->handle($store, $request->user()));
    }

    public function history(Store $store): AnonymousResourceCollection
    {
        return StoreStatusChangeResource::collection($store->statusChanges()->orderByDesc('created_at')->orderByDesc('id')->get());
    }
}
