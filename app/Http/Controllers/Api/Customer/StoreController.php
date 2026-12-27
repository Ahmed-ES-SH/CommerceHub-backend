<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Stores\Actions\CreateStore;
use App\Http\Controllers\Controller;
use App\Http\Requests\Store\CreateStoreRequest;
use App\Http\Resources\VendorStoreResource;
use App\Support\EmailLocale;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;

/** Handles customer store registration. */
#[Group('Customer', weight: 2)]
class StoreController extends Controller
{
    public function store(CreateStoreRequest $request, CreateStore $createStore): JsonResponse
    {
        $store = $createStore->handle(
            $request->user(),
            $request->validated('name'),
            $request->validated('slug'),
            $request->validated('description'),
            $request->validated('theme'),
            EmailLocale::of($request),
        );

        return (new VendorStoreResource($store))->response()->setStatusCode(201);
    }
}
