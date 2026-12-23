<?php

namespace App\Http\Controllers\Api\Vendor;

use App\Domain\Catalog\Actions\RenameProductOptions;
use App\Domain\Stores\Models\Store;
use App\Http\Controllers\Controller;
use App\Http\Requests\Vendor\ProductOptionRenameRequest;
use App\Http\Resources\VendorProductResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Support\Facades\Gate;

#[Group('Vendor', weight: 3)]
class ProductOptionRenameController extends Controller
{
    public function store(ProductOptionRenameRequest $request, int $product, Store $store, RenameProductOptions $renameProductOptions): VendorProductResource
    {
        $productModel = $store->products()->findOrFail($product);
        Gate::authorize('update', [$productModel, $store]);

        return new VendorProductResource($renameProductOptions->handle($productModel, $store, $request->validated('renames')));
    }
}
