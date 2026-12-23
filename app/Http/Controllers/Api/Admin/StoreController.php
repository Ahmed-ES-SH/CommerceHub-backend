<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Queries\ListAdminStores;
use App\Domain\Stores\Queries\LoadAdminStoreDetails;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreIndexRequest;
use App\Http\Resources\AdminStoreDetailsResource;
use App\Http\Resources\AdminStoreResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Lists and shows every store to platform admins. */
#[Group('Admin', weight: 4)]
class StoreController extends Controller
{
    public function index(StoreIndexRequest $request, ListAdminStores $listAdminStores): AnonymousResourceCollection
    {
        $stores = $listAdminStores->stores($request->user(), $request->search(), $request->status(), $request->sort())
            ->paginate($request->perPage())
            ->withQueryString();

        return AdminStoreResource::collection($stores)
            ->additional(['meta' => ['counts' => $listAdminStores->counts($request->user(), $request->search())]]);
    }

    public function show(Store $store, LoadAdminStoreDetails $loadAdminStoreDetails): AdminStoreDetailsResource
    {
        return new AdminStoreDetailsResource($loadAdminStoreDetails->handle($store));
    }
}
