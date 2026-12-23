<?php

use App\Domain\Stores\Models\Store;
use App\Support\Jobs\DeleteStoreImages;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/*
 * The images of a deleted store can't be brought back, so the job that deletes them takes a store id,
 * never a path, and deletes that store's two folders and nothing else (US-STORE-08).
 */

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

it("deletes the store's two folders and no other store's", function () {
    $others = ['stores/11/a.webp', 'stores/12/a.webp', 'products/11/a.webp', 'products/12/a.webp'];
    foreach (['stores/1/a.webp', 'products/1/a.webp', ...$others] as $path) {
        Storage::disk('images')->put($path, 'x');
    }

    (new DeleteStoreImages(1))->handle();

    expect(Storage::disk('images')->allFiles())->toEqualCanonicalizing($others);
});

it('succeeds when a folder is already gone, as for a store without a logo or on a retry', function () {
    Storage::disk('images')->put('products/1/a.webp', 'x');

    (new DeleteStoreImages(1))->handle();

    Storage::disk('images')->assertMissing('products/1/a.webp');
});

it('refuses an id below 1 when the job is created', function (int $storeId) {
    expect(fn () => new DeleteStoreImages($storeId))->toThrow(InvalidArgumentException::class);
})->with([0, -1]);

it('refuses a damaged queued payload and deletes nothing', function (string $storedId, string $exception) {
    $files = ['stores/0/a.webp', 'products/0/a.webp', 'stores/7/a.webp', 'products/7/a.webp'];
    foreach ($files as $path) {
        Storage::disk('images')->put($path, 'x');
    }
    $payload = str_replace('"storeId";i:7;', "\"storeId\";{$storedId}", serialize(new DeleteStoreImages(7)));

    expect(fn () => unserialize($payload)->handle())->toThrow($exception);

    expect(Storage::disk('images')->allFiles())->toEqualCanonicalizing($files);
})->with([
    'zero' => ['i:0;', InvalidArgumentException::class],
    'null' => ['N;', TypeError::class],
    'a path' => ['s:4:"7/..";', TypeError::class],
]);

it('deletes nothing and logs an error while a store with that id exists', function () {
    Log::spy();
    $store = Store::factory()->create();
    $files = ["stores/{$store->id}/a.webp", "products/{$store->id}/a.webp"];
    foreach ($files as $path) {
        Storage::disk('images')->put($path, 'x');
    }

    (new DeleteStoreImages($store->id))->handle();

    Storage::disk('images')->assertExists($files);
    Log::shouldHaveReceived('error')->once()->withArgs(fn (string $message, array $context) => $context === ['store_id' => $store->id]);
});

it('fails when the disk reports that a folder could not be deleted', function (string $folder) {
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('deleteDirectory')->andReturnUsing(fn (string $directory): bool => $directory !== $folder);
    Storage::set('images', $disk);

    expect(fn () => (new DeleteStoreImages(1))->handle())->toThrow(RuntimeException::class, $folder);
})->with(['stores/1', 'products/1']);

it('is tried 3 times by the queue, then logged with its store', function () {
    config(['queue.default' => 'database']);
    Log::spy();
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('deleteDirectory')->times(3)->andReturnFalse();
    Storage::set('images', $disk);
    dispatch(new DeleteStoreImages(7));

    foreach (range(1, 3) as $try) {
        Artisan::call('queue:work', ['--once' => true]);
        $this->travel(2)->minutes();
    }

    expect(DB::table('jobs')->count())->toBe(0);
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []) => ($context['store_id'] ?? null) === 7)->once();
});
