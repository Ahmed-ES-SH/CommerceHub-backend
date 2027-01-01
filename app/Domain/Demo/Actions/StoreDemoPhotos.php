<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Demo\Support\SampleData;
use App\Support\ImageProcessor;
use App\Support\StoredImage;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Puts the sample products' photos on the images disk under new names, so that a delete job which
 * still waits for an earlier restore's files can't remove them.
 */
class StoreDemoPhotos
{
    public function __construct(private readonly ImageProcessor $imageProcessor) {}

    /**
     * @param  list<array{slug: string, photos: list<array{file: string}>}>  $products
     * @return array<string, list<StoredImage>> by product slug, in the order of the product's photos
     */
    public function handle(int $storeId, array $products): array
    {
        $stored = [];

        try {
            foreach ($products as $product) {
                foreach ($product['photos'] as $photo) {
                    $bytes = file_get_contents(SampleData::path("photos/{$photo['file']}"));
                    $stored[$product['slug']][] = $this->imageProcessor->storeProductImage($bytes, $storeId);
                }
            }
        } catch (Throwable $exception) {
            $this->discard($stored);

            throw $exception;
        }

        return $stored;
    }

    /**
     * Removes what handle() wrote, for a restore that did not happen.
     *
     * @param  array<string, list<StoredImage>>  $stored
     */
    public function discard(array $stored): void
    {
        $paths = collect($stored)
            ->flatten()
            ->flatMap(fn (StoredImage $image): array => ImageProcessor::productImagePaths($image->objectKey))
            ->all();

        Storage::disk(config('commerce.image.disk'))->delete($paths);
    }
}
