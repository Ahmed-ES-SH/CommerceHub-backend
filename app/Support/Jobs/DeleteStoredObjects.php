<?php

namespace App\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes replaced or removed image objects from the images disk (research R11). Dispatched
 * after commit, so a rolled-back change never loses the files it still points to.
 */
class DeleteStoredObjects implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $paths
     */
    public function __construct(public array $paths)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        Storage::disk(config('commerce.image.disk'))->delete($this->paths);
    }
}
