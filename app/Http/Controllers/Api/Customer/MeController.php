<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\MeResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

/**
 * `GET /api/me` (US-AUTH-02): who is signed in and which roles they hold.
 */
#[Group('Customer', weight: 2)]
class MeController extends Controller
{
    public function __invoke(Request $request): MeResource
    {
        return new MeResource($request->user()->loadMissing('store'));
    }
}
