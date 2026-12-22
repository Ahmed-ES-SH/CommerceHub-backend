<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Resources\StoreCardResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Public', weight: 1)]
class StoreDirectoryController extends Controller
{
    public function __invoke(): AnonymousResourceCollection
    {
        $stores = Store::query()->sellable()
            ->withPublicProductCount()
            ->orderBy('name')->orderBy('id')->paginate(24);

        return StoreCardResource::collection($stores);
    }
}
