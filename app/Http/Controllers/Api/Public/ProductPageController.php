<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Queries\FindPublicStore;
use App\Http\Controllers\Controller;
use App\Http\Resources\ProductPageResource;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Dedoc\Scramble\Attributes\Group;

#[Group('Public', weight: 1)]
class ProductPageController extends Controller
{
    public function __invoke(string $slug, string $productSlug, FindPublicStore $findPublicStore): ProductPageResource
    {
        $store = $findPublicStore->handle($slug);
        $product = $store->products()->where('slug', $productSlug)
            ->where('status', ProductStatus::Active)->withCardRelations()->with('category')->first();

        if ($product === null) {
            throw new ApiException(ErrorCode::NotFound, 'The requested product was not found.');
        }

        $store->loadPublicProductCount();
        $product->setRelation('store', $store);

        return new ProductPageResource($product);
    }
}
