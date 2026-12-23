<?php

namespace App\Domain\Stores\Actions;

use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use App\Support\Jobs\DeleteStoreImages;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Replaces a store's logo (US-STORE-06, FR-009). The image is processed before the transaction; the
 * new files are removed if the save fails, with the store's folders if the store was deleted
 * meanwhile, and the old files are deleted only after commit.
 */
class UpdateStoreLogo
{
    public function __construct(private readonly ImageProcessor $imageProcessor) {}

    /**
     * @throws ValidationException when the upload is not an accepted image or is too large
     * @throws ModelNotFoundException when the store was deleted while the image was processed
     */
    public function handle(Store $store, UploadedFile $logo): Store
    {
        $storedImage = $this->imageProcessor->storeStoreLogo($logo, $store->id);

        try {
            $oldKey = DB::transaction(function () use ($store, $storedImage): ?string {
                $lockedStore = Store::query()->lockForUpdate()->findOrFail($store->id);
                $oldKey = $lockedStore->logo_object_key;
                $lockedStore->logo_object_key = $storedImage->objectKey;
                $lockedStore->save();

                return $oldKey;
            });
        } catch (ModelNotFoundException $exception) {
            dispatch(new DeleteStoreImages($store->id));

            throw $exception;
        } catch (Throwable $exception) {
            Storage::disk(config('commerce.image.disk'))->delete(ImageProcessor::logoPaths($storedImage->objectKey));

            throw $exception;
        }

        DB::afterCommit(function () use ($oldKey, $store): void {
            if ($oldKey !== null) {
                dispatch(new DeleteStoredObjects(ImageProcessor::logoPaths($oldKey)));
            }

            dispatch(RevalidateStorefront::forStore($store));
            dispatch(RevalidateStorefront::forPlatformHome());
        });

        return $store->refresh();
    }
}
