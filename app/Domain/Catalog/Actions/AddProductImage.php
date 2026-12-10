<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

class AddProductImage
{
    public function __construct(private readonly ImageProcessor $imageProcessor) {}

    public function handle(Product $product, Store $store, UploadedFile $image, ?string $altText): ProductImage
    {
        $storedImage = $this->imageProcessor->storeProductImage($image, $store->id);

        try {
            $productImage = DB::transaction(function () use ($product, $store, $storedImage, $altText): ProductImage {
                DB::afterCommit(fn () => dispatch(RevalidateStorefront::forStore($store)));

                return $product->images()->create([
                    'store_id' => $store->id,
                    'object_key' => $storedImage->objectKey,
                    'alt_text' => $altText,
                    'width' => $storedImage->width,
                    'height' => $storedImage->height,
                    'sort_order' => (int) $product->images()->max('sort_order') + 1,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk(config('commerce.image.disk'))->delete(ImageProcessor::productImagePaths($storedImage->objectKey));

            throw $exception;
        }

        return $productImage;
    }
}
