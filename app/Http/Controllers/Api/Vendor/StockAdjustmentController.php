<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Actions\AdjustStock;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\StockAdjustmentRequest;
use App\Http\Resources\VariantResource;
use App\Support\Jobs\RevalidateStorefront;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Support\Facades\Gate;

#[Group('Vendor', weight: 3)]
class StockAdjustmentController extends Controller
{
    public function store(StockAdjustmentRequest $request, int $variantId, Store $store, AdjustStock $adjustStock): VariantResource
    {
        $variant = ProductVariant::query()->with('product')->where('store_id', $store->id)->findOrFail($variantId);
        Gate::authorize('update', [$variant->product, $store]);
        $adjustStock->handle($variant, $request->integer('delta'), $request->validated('note'), $request->user());
        dispatch(RevalidateStorefront::forStore($store));

        return new VariantResource($variant->refresh());
    }
}
