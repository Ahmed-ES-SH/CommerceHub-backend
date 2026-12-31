<?php

namespace App\Http\Controllers\Api\Customer;

use App\Domain\Identity\Actions\UpdateProfile;
use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateProfileRequest;
use App\Http\Resources\MeResource;
use App\Support\EmailLocale;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

/**
 * The signed-in user: who they are and which roles they hold (US-AUTH-02), and changes to their name,
 * email and password (US-AUTH-05) and language (US-I18N-06).
 */
#[Group('Customer', weight: 2)]
class MeController extends Controller
{
    public function show(Request $request): MeResource
    {
        return new MeResource($request->user()->loadMissing('store'));
    }

    public function update(UpdateProfileRequest $request, UpdateProfile $updateProfile): MeResource
    {
        return new MeResource($updateProfile->handle($request->user(), $request->changes(), EmailLocale::of($request))->load('store'));
    }
}
