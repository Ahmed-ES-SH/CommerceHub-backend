<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Inventory\Actions\AdjustProductStock;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\ProductStockAdjustmentRequest;
use App\Http\Resources\StockRowResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

#[Group('Vendor', weight: 3)]
class ProductStockAdjustmentController extends Controller
{
    public function store(ProductStockAdjustmentRequest $request, int $product, Store $store, AdjustProductStock $adjustProductStock): AnonymousResourceCollection
    {
        $productModel = $store->products()->findOrFail($product);
        Gate::authorize('update', [$productModel, $store]);
        $variants = $adjustProductStock->handle($productModel, $store, $request->user(), $request->changesByVariantId(), $request->validated('note'));

        return StockRowResource::collection($variants);
    }
}
