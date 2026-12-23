<?php

use App\Domain\Stores\Actions\UpdateStoreLogo;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * Images are read from the public disk at /storage in local development. These tests use the real
 * disks of config/filesystems.php, not fakes, and delete only what they write.
 */

describe('FR-009 local image serving', function () {
    it('opens a stored logo at its /storage address without a signature', function () {
        config(['commerce.image.disk' => 'public']);
        $store = app(UpdateStoreLogo::class)->handle(Store::factory()->create(), UploadedFile::fake()->image('logo.png', 300, 200));

        try {
            $this->get(parse_url($store->logoUrls()[128], PHP_URL_PATH))
                ->assertOk()
                ->assertHeader('Content-Type', 'image/webp');
        } finally {
            $disk = Storage::disk('public');
            $disk->delete(ImageProcessor::logoPaths($store->logo_object_key));

            // The store's folder and the one above it, unless development files are in them.
            foreach ([dirname($store->logo_object_key), dirname($store->logo_object_key, 2)] as $directory) {
                if ($disk->allFiles($directory) === []) {
                    $disk->deleteDirectory($directory);
                }
            }
        }
    });

    it('answers 404 for a file of the private disk', function () {
        $directory = 'serving-test-'.Str::uuid();
        Storage::disk('local')->put("{$directory}/secret.txt", 'secret');

        try {
            $this->get("/storage/{$directory}/secret.txt")->assertNotFound();
        } finally {
            Storage::disk('local')->deleteDirectory($directory);
        }
    });
});
