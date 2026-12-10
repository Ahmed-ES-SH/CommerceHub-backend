<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Catalog\Actions\AddProductImage;
use App\Domain\Catalog\Actions\DeleteProductImage;
use App\Domain\Catalog\Actions\UpdateProductImage;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\ProductImageRequest;
use App\Http\Requests\Vendor\UpdateProductImageRequest;
use App\Http\Resources\ProductImageResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

#[Group('Vendor', weight: 3)]
class ProductImageController extends Controller
{
    public function store(ProductImageRequest $request, int $product, Store $store, AddProductImage $addProductImage): JsonResponse
    {
        $productModel = $store->products()->findOrFail($product);
        Gate::authorize('update', [$productModel, $store]);
        $productImage = $addProductImage->handle($productModel, $store, $request->file('image'), $request->validated('alt_text'));

        return (new ProductImageResource($productImage))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateProductImageRequest $request, int $product, int $imageId, Store $store, UpdateProductImage $updateProductImage): ProductImageResource
    {
        $productModel = $store->products()->findOrFail($product);
        $productImage = $productModel->images()->findOrFail($imageId);
        Gate::authorize('update', [$productModel, $store]);

        return new ProductImageResource($updateProductImage->handle($productImage, $store, $request->validated()));
    }

    public function destroy(int $product, int $imageId, Store $store, DeleteProductImage $deleteProductImage): Response
    {
        $productModel = $store->products()->findOrFail($product);
        $productImage = $productModel->images()->findOrFail($imageId);
        Gate::authorize('update', [$productModel, $store]);
        $deleteProductImage->handle($productImage, $store);

        return response()->noContent();
    }
}
