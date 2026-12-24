<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Alerts\Actions\ResolveAdminAlert;
use App\Domain\Alerts\Models\AdminAlert;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResolveAlertRequest;
use App\Http\Resources\AdminAlertResource;
use Dedoc\Scramble\Attributes\Group;

/** Lets platform admins close alerts. */
#[Group('Admin', weight: 4)]
class AlertController extends Controller
{
    public function resolve(ResolveAlertRequest $request, AdminAlert $alert, ResolveAdminAlert $resolveAdminAlert): AdminAlertResource
    {
        $resolved = $resolveAdminAlert->handle($alert, $request->user()->id, $request->note());

        return new AdminAlertResource($resolved->load(['order', 'store', 'resolver']));
    }
}
