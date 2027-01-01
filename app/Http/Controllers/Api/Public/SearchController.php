<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Queries\SearchProducts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\SearchRequest;
use App\Http\Resources\ProductCardResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Public', weight: 1)]
class SearchController extends Controller
{
    public function __invoke(SearchRequest $request, SearchProducts $searchProducts): AnonymousResourceCollection
    {
        $term = $request->validated('q');
        $products = $searchProducts->handle($term, $request->validated('store'), $request->sort());

        return ProductCardResource::collection($products)
            ->additional(['meta' => $searchProducts->summary($term)]);
    }
}
