<?php

namespace App\Support\Jobs;

use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\SecretRedactor;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Deletes every image of a deleted store (US-STORE-08). The files can't be brought back, so the job
 * takes a store id and never a path, refuses an id below 1, and deletes nothing while a store with
 * that id exists. A folder that is already gone counts as deleted, so a retry can finish.
 */
#[Tries(3)]
#[Backoff(10, 60)]
class DeleteStoreImages implements ShouldQueue
{
    use Queueable;

    /**
     * @throws InvalidArgumentException when the id is below 1
     */
    public function __construct(public readonly int $storeId)
    {
        $this->ensureValidStoreId();
        $this->afterCommit();
    }

    /**
     * @throws InvalidArgumentException when the queued id is below 1
     * @throws RuntimeException when a folder can't be deleted, so the queue retries
     */
    public function handle(): void
    {
        // Checked again: a queued payload is restored without running the constructor.
        $this->ensureValidStoreId();

        if (Store::query()->whereKey($this->storeId)->exists()) {
            Log::error('Store images were not deleted: the store still exists.', ['store_id' => $this->storeId]);

            return;
        }

        $disk = Storage::disk(config('commerce.image.disk'));

        // On S3 and R2 a folder is a key prefix that ends in a slash, so store 1 never matches 12.
        foreach (ImageProcessor::storeDirectories($this->storeId) as $directory) {
            // The local disk reports a failure by returning false; R2 throws.
            if (! $disk->deleteDirectory($directory)) {
                throw new RuntimeException("Could not delete the image folder {$directory}.");
            }
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Deleting the images of a deleted store failed after every retry.', [
            'store_id' => $this->storeId,
            'error' => SecretRedactor::redact($exception?->getMessage() ?? ''),
        ]);
    }

    private function ensureValidStoreId(): void
    {
        if ($this->storeId < 1) {
            throw new InvalidArgumentException("A store id is 1 or more, not {$this->storeId}.");
        }
    }
}
