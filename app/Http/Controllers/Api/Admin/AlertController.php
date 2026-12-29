<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Alerts\Actions\ResolveAdminAlert;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Alerts\Queries\ListAdminAlerts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AlertIndexRequest;
use App\Http\Requests\Admin\ResolveAlertRequest;
use App\Http\Resources\AdminAlertResource;
use App\Http\Resources\AdminAlertRowResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Lists and counts the alerts for platform admins, and lets them close one. */
#[Group('Admin', weight: 4)]
class AlertController extends Controller
{
    public function index(AlertIndexRequest $request, ListAdminAlerts $listAdminAlerts): AnonymousResourceCollection
    {
        $alerts = $listAdminAlerts->alerts($request->state(), $request->type(), $request->storeSlug())
            ->paginate($request->perPage())
            ->withQueryString();
        $mostUrgent = $listAdminAlerts->mostUrgent();

        return AdminAlertRowResource::collection($alerts)->additional(['meta' => [
            'counts' => $listAdminAlerts->counts(),
            'type_counts' => $listAdminAlerts->typeCounts($request->state()),
            'filter_stores' => $listAdminAlerts->filterStores($request->state()),
            'most_urgent' => $mostUrgent === null ? null : new AdminAlertRowResource($mostUrgent),
        ]]);
    }

    public function count(ListAdminAlerts $listAdminAlerts): JsonResponse
    {
        return response()->json(['data' => ['open' => $listAdminAlerts->openCount()]]);
    }

    public function resolve(ResolveAlertRequest $request, AdminAlert $alert, ResolveAdminAlert $resolveAdminAlert): AdminAlertResource
    {
        $resolved = $resolveAdminAlert->handle($alert, $request->user()->id, $request->note());

        return new AdminAlertResource($resolved->load(['order', 'store', 'resolver']));
    }
}
