<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Queries\SearchProducts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\SearchRequest;
use App\Http\Resources\ProductCardResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SearchController extends Controller
{
    public function __invoke(SearchRequest $request, SearchProducts $searchProducts): AnonymousResourceCollection
    {
        return ProductCardResource::collection($searchProducts->handle($request->validated('q')));
    }
}
