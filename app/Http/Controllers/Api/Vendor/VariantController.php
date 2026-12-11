<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Catalog\Actions\AddVariant;
use App\Domain\Catalog\Actions\UpdateVariant;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\StoreVariantRequest;
use App\Http\Requests\Vendor\UpdateVariantRequest;
use App\Http\Resources\VariantResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

#[Group('Vendor', weight: 3)]
class VariantController extends Controller
{
    public function store(StoreVariantRequest $request, int $product, Store $store, AddVariant $addVariant): JsonResponse
    {
        $productModel = $store->products()->findOrFail($product);
        Gate::authorize('update', [$productModel, $store]);
        $variant = $addVariant->handle($productModel, $store, $request->user(), $request->validated());

        return (new VariantResource($variant))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateVariantRequest $request, int $product, int $variantId, Store $store, UpdateVariant $updateVariant): VariantResource
    {
        $productModel = $store->products()->findOrFail($product);
        $variant = $productModel->variants()->findOrFail($variantId);
        Gate::authorize('update', [$productModel, $store]);

        return new VariantResource($updateVariant->handle($variant, $productModel, $store, $request->validated()));
    }
}
