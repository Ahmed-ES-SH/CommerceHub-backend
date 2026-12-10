<?php

use App\Support\Jobs\DeleteStoredObjects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Old image objects are deleted by a queued job that only runs once the change that replaced
 * them has committed (research R11).
 */

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

it('deletes the given objects from the images disk', function () {
    Storage::disk('images')->put('products/1/abc_400.webp', 'x');
    Storage::disk('images')->put('products/1/keep_400.webp', 'x');

    (new DeleteStoredObjects(['products/1/abc_400.webp']))->handle();

    Storage::disk('images')->assertMissing('products/1/abc_400.webp');
    Storage::disk('images')->assertExists('products/1/keep_400.webp');
});

it('runs only once the surrounding transaction commits', function () {
    Storage::disk('images')->put('products/1/rolled_back_400.webp', 'x');
    Storage::disk('images')->put('products/1/committed_400.webp', 'x');

    try {
        DB::transaction(function () {
            DeleteStoredObjects::dispatch(['products/1/rolled_back_400.webp']);

            throw new RuntimeException('Rolled back.');
        });
    } catch (RuntimeException) {
    }
    DB::transaction(fn () => DeleteStoredObjects::dispatch(['products/1/committed_400.webp']));

    Storage::disk('images')->assertExists('products/1/rolled_back_400.webp');
    Storage::disk('images')->assertMissing('products/1/committed_400.webp');
});
