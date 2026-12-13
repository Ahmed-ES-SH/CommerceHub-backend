<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveStoreRequest;
use App\Http\Requests\Admin\RejectStoreRequest;
use App\Http\Resources\AdminStoreResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/** Handles platform admin store approval and rejection. */
#[Group('Admin', weight: 4)]
class StoreReviewController extends Controller
{
    public function approve(ApproveStoreRequest $request, Store $store, ChangeStoreStatus $changeStoreStatus): AdminStoreResource
    {
        Gate::authorize('review', $store);
        $store = $changeStoreStatus->handle(
            $store,
            StoreStatus::Active,
            StoreActorType::Admin,
            $request->user(),
            expectedUpdatedAt: Carbon::parse($request->validated('updated_at')),
        );

        return new AdminStoreResource($store->load('owner'));
    }

    public function reject(RejectStoreRequest $request, Store $store, ChangeStoreStatus $changeStoreStatus): AdminStoreResource
    {
        Gate::authorize('review', $store);
        $store = $changeStoreStatus->handle(
            $store,
            StoreStatus::Rejected,
            StoreActorType::Admin,
            $request->user(),
            $request->validated('reason'),
            Carbon::parse($request->validated('updated_at')),
        );

        return new AdminStoreResource($store->load('owner'));
    }
}
