<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Queries\ListStores;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\StoreDirectoryRequest;
use App\Http\Resources\StoreCardResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Public', weight: 1)]
class StoreDirectoryController extends Controller
{
    public function __invoke(StoreDirectoryRequest $request, ListStores $listStores): AnonymousResourceCollection
    {
        return StoreCardResource::collection($listStores->handle($request->validated('category')))
            ->additional(['meta' => ['all_total' => $listStores->openStoreCount()]]);
    }
}
