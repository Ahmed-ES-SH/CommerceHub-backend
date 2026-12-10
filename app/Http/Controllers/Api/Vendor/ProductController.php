<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Catalog\Actions\CreateProduct;
use App\Domain\Catalog\Actions\DeleteOrArchiveProduct;
use App\Domain\Catalog\Actions\UpdateProduct;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\ProductIndexRequest;
use App\Http\Requests\Vendor\StoreProductRequest;
use App\Http\Requests\Vendor\UpdateProductRequest;
use App\Http\Resources\VendorProductResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

#[Group('Vendor', weight: 3)]
class ProductController extends Controller
{
    public function index(ProductIndexRequest $request, Store $store): AnonymousResourceCollection
    {
        $products = $store->products()
            ->with(['variants', 'images'])
            ->when($request->validated('status'), fn ($query, string $status) => $query->where('status', $status))
            ->when($request->validated('q'), function ($query, string $search): void {
                $pattern = '%'.addcslashes($search, '\%_').'%';
                $query->where(function ($productQuery) use ($pattern): void {
                    $productQuery->where('name', 'ilike', $pattern)
                        ->orWhereHas('variants', fn ($variants) => $variants->where('sku', 'ilike', $pattern));
                });
            })
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->perPage())
            ->withQueryString();

        return VendorProductResource::collection($products);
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

    public function destroy(int $product, Store $store, DeleteOrArchiveProduct $deleteOrArchiveProduct): Response|VendorProductResource
    {
        $model = $store->products()->with(['variants', 'images'])->findOrFail($product);
        Gate::authorize('delete', [$model, $store]);
        if ($deleteOrArchiveProduct->handle($model, $store)) {
            return response()->noContent();
        }

        return new VendorProductResource($model->refresh()->load(['variants', 'images']));
    }
}
