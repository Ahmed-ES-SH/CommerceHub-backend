<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;

class UpdateProductImage
{
    /** @param array{alt_text?: ?string, sort_order?: int} $attributes */
    public function handle(ProductImage $productImage, Store $store, array $attributes): ProductImage
    {
        DB::transaction(function () use ($productImage, $store, $attributes): void {
            $productImage->fill($attributes)->save();

            DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));
        });

        return $productImage->refresh();
    }
}
