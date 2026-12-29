<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Reporting\Queries\VendorStats;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Resources\VendorStatsResource;
use Dedoc\Scramble\Attributes\Group;

/**
 * The numbers of the authenticated vendor's Overview (US-STAT-01).
 */
#[Group('Vendor', weight: 3)]
class StatsController extends Controller
{
    public function show(Store $store, VendorStats $vendorStats): VendorStatsResource
    {
        return new VendorStatsResource($vendorStats->handle($store));
    }
}
