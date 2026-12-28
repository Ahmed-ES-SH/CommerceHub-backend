<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Catalog\Queries\SearchProducts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ProductIndexRequest;
use App\Http\Resources\AdminFeaturedProductResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/** Searches the products on sale, for platform admins to feature one. */
#[Group('Admin', weight: 4)]
class ProductController extends Controller
{
    public function index(ProductIndexRequest $request, SearchProducts $searchProducts): AnonymousResourceCollection
    {
        $products = $searchProducts->matching($request->search())
            ->withAdminFeaturedRelations()
            ->paginate($request->perPage())
            ->withQueryString();

        return AdminFeaturedProductResource::collection($products);
    }
}
