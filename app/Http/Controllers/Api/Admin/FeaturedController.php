<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Catalog\Actions\ModerateFeaturedProduct;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Queries\ListFeaturedProducts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\FeaturedDecisionRequest;
use App\Http\Resources\AdminFeaturedProductResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Request;

/** Shows platform admins the requests for the home page and what is on it, and saves their decisions. */
#[Group('Admin', weight: 4)]
class FeaturedController extends Controller
{
    /** @return array{data: array{nominated: array<int, array<string, mixed>>, featured: array<int, array<string, mixed>>}, meta: array{nominated_total: int}} */
    public function index(Request $request, ListFeaturedProducts $listFeaturedProducts): array
    {
        return [
            'data' => [
                'nominated' => AdminFeaturedProductResource::collection($listFeaturedProducts->nominated())->resolve($request),
                'featured' => AdminFeaturedProductResource::collection($listFeaturedProducts->featured())->resolve($request),
            ],
            'meta' => ['nominated_total' => $listFeaturedProducts->nominatedTotal()],
        ];
    }

    public function decision(
        FeaturedDecisionRequest $request,
        Product $product,
        ModerateFeaturedProduct $moderateFeaturedProduct,
    ): AdminFeaturedProductResource {
        $moderateFeaturedProduct->handle($product, $request->decision(), $request->user());

        return new AdminFeaturedProductResource(Product::query()->withAdminFeaturedRelations()->findOrFail($product->id));
    }
}
