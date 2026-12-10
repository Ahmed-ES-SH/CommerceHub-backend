<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Resources\StoreCardResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class StoreDirectoryController extends Controller
{
    public function __invoke(): AnonymousResourceCollection
    {
        return StoreCardResource::collection(Store::query()->sellable()->orderBy('name')->orderBy('id')->paginate(24));
    }
}
