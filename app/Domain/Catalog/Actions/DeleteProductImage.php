<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

class DeleteProductImage
{
    public function handle(ProductImage $productImage, Store $store): void
    {
        DB::transaction(function () use ($productImage, $store): void {
            $paths = ImageProcessor::productImagePaths($productImage->object_key);
            $productImage->delete();

            DB::afterCommit(fn () => dispatch(new DeleteStoredObjects($paths)));
            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
        });
    }
}
