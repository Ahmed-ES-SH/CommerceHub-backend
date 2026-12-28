<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Queries\FindPublicStore;
use App\Domain\Catalog\Queries\StoreProducts;
use App\Domain\StorePages\Queries\LoadPageGoods;
use App\Http\Controllers\Controller;
use App\Http\Requests\Public\StoreProductsRequest;
use App\Http\Resources\PageGoodsResource;
use App\Http\Resources\ProductCardResource;
use App\Http\Resources\StorefrontResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Public', weight: 1)]
class StorefrontController extends Controller
{
    public function show(string $slug, FindPublicStore $findPublicStore): StorefrontResource
    {
        $store = $findPublicStore->handle($slug)->loadPublicProductCount();

        return new StorefrontResource($store->load('page'));
    }

    public function pageData(string $slug, FindPublicStore $findPublicStore, LoadPageGoods $loadPageGoods): PageGoodsResource
    {
        return new PageGoodsResource($loadPageGoods->forShoppers($findPublicStore->handle($slug)));
    }

    public function products(StoreProductsRequest $request, string $slug, FindPublicStore $findPublicStore, StoreProducts $storeProducts): AnonymousResourceCollection
    {
        $store = $findPublicStore->handle($slug);

        return ProductCardResource::collection($storeProducts->handle($store, $request->validated('category')));
    }
}
