<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Stores\Actions\RemoveStoreLogo;
use App\Domain\Stores\Actions\UpdateStoreLogo;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\StoreLogoRequest;
use App\Http\Resources\VendorStoreResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Support\Facades\Gate;

/** Handles logo uploads and removals for the authenticated vendor's store. */
#[Group('Vendor', weight: 3)]
class StoreLogoController extends Controller
{
    public function update(StoreLogoRequest $request, Store $store, UpdateStoreLogo $updateStoreLogo): VendorStoreResource
    {
        Gate::authorize('updateLogo', $store);

        return new VendorStoreResource($updateStoreLogo->handle($store, $request->file('logo')));
    }

    public function destroy(Store $store, RemoveStoreLogo $removeStoreLogo): VendorStoreResource
    {
        Gate::authorize('updateLogo', $store);

        return new VendorStoreResource($removeStoreLogo->handle($store));
    }
}
