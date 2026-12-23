<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\InventoryMovementIndexRequest;
use App\Http\Resources\InventoryMovementResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

#[Group('Vendor', weight: 3)]
class InventoryMovementController extends Controller
{
    public function index(InventoryMovementIndexRequest $request, Store $store): AnonymousResourceCollection
    {
        $movements = InventoryMovement::query()
            ->where('store_id', $store->id)
            ->when($request->validated('variant_id'), fn ($query, int $variantId) => $query->where('variant_id', $variantId))
            ->when($request->validated('product_id'), fn ($query, int $productId) => $query->whereIn(
                'variant_id',
                ProductVariant::query()->select('id')->where('product_id', $productId),
            ))
            ->when($request->boolean('on_hand_changed'), fn ($query) => $query->where('on_hand_delta', '<>', 0))
            ->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->perPage())->withQueryString();

        return InventoryMovementResource::collection($movements);
    }
}
