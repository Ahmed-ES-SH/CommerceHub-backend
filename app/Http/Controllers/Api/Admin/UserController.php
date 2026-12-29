<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Queries\ListUsers;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UserIndexRequest;
use App\Http\Resources\AdminUserResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Lists every account to platform admins. */
#[Group('Admin', weight: 4)]
class UserController extends Controller
{
    public function index(UserIndexRequest $request, ListUsers $listUsers): AnonymousResourceCollection
    {
        $users = $listUsers->users($request->user(), $request->search(), $request->role(), $request->sort())
            ->paginate($request->perPage())
            ->withQueryString();

        return AdminUserResource::collection($users)->additional(['meta' => [
            'counts' => $listUsers->counts($request->user(), $request->search()),
            'hides_people' => PersonalDataMask::hidesRealPeople($request->user()),
        ]]);
    }
}
