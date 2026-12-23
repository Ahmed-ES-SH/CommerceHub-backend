<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Queries\LoadAdminStoreDetails;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ApproveStoreRequest;
use App\Http\Requests\Admin\RejectStoreRequest;
use App\Http\Requests\Admin\SuspendStoreRequest;
use App\Http\Resources\AdminStoreDetailsResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;

/** Handles the platform admin's decisions about a store: approve, reject, suspend and reactivate. */
#[Group('Admin', weight: 4)]
class StoreReviewController extends Controller
{
    public function approve(
        ApproveStoreRequest $request,
        Store $store,
        ChangeStoreStatus $changeStoreStatus,
        LoadAdminStoreDetails $loadAdminStoreDetails,
    ): AdminStoreDetailsResource {
        Gate::authorize('review', $store);
        // A suspended store may become active too, but only by reactivation.
        $store = $changeStoreStatus->handle(
            $store,
            StoreStatus::Active,
            StoreActorType::Admin,
            $request->user(),
            expectedUpdatedAt: Carbon::parse($request->validated('updated_at')),
            expectedStatus: StoreStatus::Pending,
        );

        return new AdminStoreDetailsResource($loadAdminStoreDetails->handle($store));
    }

    public function reject(
        RejectStoreRequest $request,
        Store $store,
        ChangeStoreStatus $changeStoreStatus,
        LoadAdminStoreDetails $loadAdminStoreDetails,
    ): AdminStoreDetailsResource {
        Gate::authorize('review', $store);
        $store = $changeStoreStatus->handle(
            $store,
            StoreStatus::Rejected,
            StoreActorType::Admin,
            $request->user(),
            $request->validated('reason'),
            Carbon::parse($request->validated('updated_at')),
        );

        return new AdminStoreDetailsResource($loadAdminStoreDetails->handle($store));
    }

    public function suspend(
        SuspendStoreRequest $request,
        Store $store,
        ChangeStoreStatus $changeStoreStatus,
        LoadAdminStoreDetails $loadAdminStoreDetails,
    ): AdminStoreDetailsResource {
        Gate::authorize('review', $store);
        $store = $changeStoreStatus->handle(
            $store,
            StoreStatus::Suspended,
            StoreActorType::Admin,
            $request->user(),
            $request->validated('reason'),
        );

        return new AdminStoreDetailsResource($loadAdminStoreDetails->handle($store));
    }

    public function reactivate(
        Request $request,
        Store $store,
        ChangeStoreStatus $changeStoreStatus,
        LoadAdminStoreDetails $loadAdminStoreDetails,
    ): AdminStoreDetailsResource {
        Gate::authorize('review', $store);
        // A waiting store may become active too, but only by approval, which checks what was read.
        $store = $changeStoreStatus->handle(
            $store,
            StoreStatus::Active,
            StoreActorType::Admin,
            $request->user(),
            expectedStatus: StoreStatus::Suspended,
        );

        return new AdminStoreDetailsResource($loadAdminStoreDetails->handle($store));
    }
}
