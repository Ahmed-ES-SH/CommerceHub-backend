<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Stores\Queries\CheckStoreSlug;
use App\Http\Controllers\Controller;
use App\Http\Requests\Store\CheckStoreSlugRequest;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

/** Says whether a web address is free while a store is being opened. */
#[Group('Customer', weight: 2)]
class StoreSlugController extends Controller
{
    public function __invoke(CheckStoreSlugRequest $request, CheckStoreSlug $checkStoreSlug): JsonResponse
    {
        return response()->json(['data' => $checkStoreSlug->handle($request->slug())]);
    }
}
