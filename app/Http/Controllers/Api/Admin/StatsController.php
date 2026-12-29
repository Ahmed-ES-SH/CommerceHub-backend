<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Reporting\Queries\PlatformStats;
use App\Http\Controllers\Controller;
use App\Http\Resources\PlatformStatsResource;
use Dedoc\Scramble\Attributes\Group;

/** The numbers of the platform admin's Overview (US-STAT-02). */
#[Group('Admin', weight: 4)]
class StatsController extends Controller
{
    public function show(PlatformStats $platformStats): PlatformStatsResource
    {
        return new PlatformStatsResource($platformStats->handle());
    }
}
