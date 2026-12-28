<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Catalog\Actions\CreateProduct;
use App\Domain\Catalog\Actions\DeleteProduct;
use App\Domain\Catalog\Actions\NominateProduct;
use App\Domain\Catalog\Actions\UpdateProduct;
use App\Domain\Catalog\Queries\ListVendorProducts;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\ProductIndexRequest;
use App\Http\Requests\Vendor\StoreProductRequest;
use App\Http\Requests\Vendor\UpdateProductRequest;
use App\Http\Resources\VendorProductResource;
use App\Http\Resources\VendorProductSummaryResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

#[Group('Vendor', weight: 3)]
class ProductController extends Controller
{
    public function index(ProductIndexRequest $request, Store $store, ListVendorProducts $listVendorProducts): AnonymousResourceCollection
    {
        $filters = $request->filters();
        $products = $listVendorProducts->products($store, $filters)
            ->paginate($request->perPage())
            ->withQueryString();

        return VendorProductSummaryResource::collection($products)
            ->additional(['meta' => ['counts' => $listVendorProducts->counts($store, $filters->search)]]);
    }

    public function store(StoreProductRequest $request, Store $store, CreateProduct $createProduct): JsonResponse
    {
        $product = $createProduct->handle($store, $request->validated(), $request->user());

        return (new VendorProductResource($product))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(int $product, Store $store): VendorProductResource
    {
        $model = $store->products()->with(['variants', 'images'])->findOrFail($product);
        Gate::authorize('view', [$model, $store]);

        return new VendorProductResource($model);
    }

    public function update(UpdateProductRequest $request, int $product, Store $store, UpdateProduct $updateProduct): VendorProductResource
    {
        $model = $store->products()->findOrFail($product);
        Gate::authorize('update', [$model, $store]);

        return new VendorProductResource($updateProduct->handle($model, $store, $request->validated()));
    }

    public function nominate(int $product, Store $store, NominateProduct $nominateProduct): VendorProductResource
    {
        $model = $store->products()->findOrFail($product);
        Gate::authorize('update', [$model, $store]);

        return new VendorProductResource($nominateProduct->handle($model));
    }

    public function destroy(int $product, Store $store, DeleteProduct $deleteProduct): Response
    {
        $model = $store->products()->findOrFail($product);
        Gate::authorize('delete', [$model, $store]);
        $deleteProduct->handle($model, $store);

        return response()->noContent();
    }
}
