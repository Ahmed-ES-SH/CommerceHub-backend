<?php

use App\Domain\Stores\Models\Store;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/*
 * A page left open for a deleted store must not change the seller's next one, so a change may name
 * the store it is meant for.
 */

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');

    $this->store = Store::factory()->rejected()->create();
    $this->store->update(['logo_object_key' => "stores/{$this->store->id}/".Str::uuid()]);
    $this->savedAttributes = $this->store->fresh()->getAttributes();
});

dataset('store changes', [
    'details' => ['patchJson', '/api/vendor/store', fn (int $storeId) => ['store_id' => $storeId, 'name' => 'Changed']],
    'logo upload, a multipart form' => ['post', '/api/vendor/store/logo', fn (int $storeId) => [
        'store_id' => (string) $storeId,
        'logo' => UploadedFile::fake()->image('logo.png', 300, 200),
    ]],
    'logo removal' => ['deleteJson', '/api/vendor/store/logo', fn (int $storeId) => ['store_id' => $storeId]],
    'resubmission' => ['postJson', '/api/vendor/store/resubmit', fn (int $storeId) => ['store_id' => $storeId]],
]);

it('refuses a change sent for another store and changes nothing', function (string $send, string $uri, Closure $payload) {
    Queue::fake();
    $otherStore = Store::factory()->create();

    $this->actingAs($this->store->owner)->{$send}($uri, $payload($otherStore->id))
        ->assertStatus(409)
        ->assertJsonPath('code', 'STORE_CHANGED');

    expect($this->store->fresh()->getAttributes())->toBe($this->savedAttributes)
        ->and($this->store->statusChanges()->count())->toBe(0)
        ->and(Storage::disk('images')->allFiles())->toBe([]);
    Queue::assertNothingPushed();
})->with('store changes');

it("applies a change sent for the seller's own store", function (string $send, string $uri, Closure $payload) {
    $this->actingAs($this->store->owner)->{$send}($uri, $payload($this->store->id))->assertOk();

    expect($this->store->fresh()->getAttributes())->not->toBe($this->savedAttributes);
})->with('store changes');

it('rejects a store id that is not an integer with 422', function () {
    $this->actingAs($this->store->owner)->patchJson('/api/vendor/store', ['store_id' => 'first', 'name' => 'Changed'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonValidationErrors('store_id');

    expect($this->store->fresh()->getAttributes())->toBe($this->savedAttributes);
});
