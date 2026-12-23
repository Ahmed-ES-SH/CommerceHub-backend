<?php

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Actions\UpdateStoreLogo;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

describe('US2 AC6 / FR-009 store logo', function () {
    it('rejects non-images, oversized images, and disguised files with 422', function (UploadedFile $logo) {
        $store = Store::factory()->pending()->create();
        $originalKey = $store->logo_object_key;

        $this->actingAs(User::findOrFail($store->owner_id))
            ->post('/api/vendor/store/logo', ['logo' => $logo])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('logo');

        expect($store->refresh()->logo_object_key)->toBe($originalKey)
            ->and(Storage::disk('images')->allFiles())->toBe([]);
    })->with([
        'text file' => fn () => UploadedFile::fake()->createWithContent('document.pdf', 'not an image'),
        'over 2 MB' => fn () => UploadedFile::fake()->createWithContent('large.png', str_repeat('x', 2 * 1024 * 1024 + 1)),
        'disguised text file' => fn () => UploadedFile::fake()->createWithContent('logo.png', 'not an image'),
    ]);

    it('stores a valid logo in two sizes and returns its URLs and initials', function (UploadedFile $logo) {
        $store = Store::factory()->pending()->create(['name' => 'Acme Goods']);

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->post('/api/vendor/store/logo', ['logo' => $logo])
            ->assertOk()
            ->assertJsonPath('data.initials', 'AG')
            ->assertJsonStructure(['data' => ['logo' => ['key', 'urls']]]);

        $key = $response->json('data.logo.key');
        expect($key)->toMatch('/^stores\/'.$store->id.'\/[0-9a-f-]{36}$/')
            ->and($response->json('data.logo.urls'))->toHaveCount(2)->toHaveKeys(['128', '512']);
        Storage::disk('images')->assertExists("{$key}_128.webp");
        Storage::disk('images')->assertExists("{$key}_512.webp");
    })->with([
        'PNG' => fn () => UploadedFile::fake()->image('logo.png', 300, 200),
        'JPEG' => fn () => UploadedFile::fake()->image('logo.jpg', 300, 200),
    ]);

    it('deletes replaced logo files after commit and revalidates both storefront targets', function () {
        Queue::fake();
        $store = Store::factory()->pending()->create();
        $store->update(['logo_object_key' => "stores/{$store->id}/".Str::uuid()]);
        $oldPaths = ImageProcessor::logoPaths($store->logo_object_key);
        Storage::disk('images')->put($oldPaths[0], 'old-128');
        Storage::disk('images')->put($oldPaths[1], 'old-512');

        $response = $this->actingAs(User::findOrFail($store->owner_id))
            ->post('/api/vendor/store/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 200)])
            ->assertOk();

        $newKey = $response->json('data.logo.key');
        Queue::assertPushed(DeleteStoredObjects::class, fn (DeleteStoredObjects $job): bool => $job->paths === $oldPaths);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home');
        Storage::disk('images')->assertExists("{$newKey}_128.webp");
        Storage::disk('images')->assertExists("{$newKey}_512.webp");
        Storage::disk('images')->assertExists($oldPaths[0]);
        Storage::disk('images')->assertExists($oldPaths[1]);
    });

    it('removes a logo, queues cleanup and revalidation, and returns a null logo', function () {
        Queue::fake();
        $store = Store::factory()->pending()->create();
        $oldKey = "stores/{$store->id}/".Str::uuid();
        $store->update(['logo_object_key' => $oldKey]);

        $this->actingAs(User::findOrFail($store->owner_id))
            ->deleteJson('/api/vendor/store/logo')
            ->assertOk()
            ->assertJsonPath('data.logo', null);

        expect($store->refresh()->logo_object_key)->toBeNull();
        Queue::assertPushed(DeleteStoredObjects::class, fn (DeleteStoredObjects $job): bool => $job->paths === ImageProcessor::logoPaths($oldKey));
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home');
    });

    it('returns store initials when there is no logo', function (string $name, string $initials) {
        $store = Store::factory()->pending()->create(['name' => $name, 'logo_object_key' => null]);

        $this->actingAs(User::findOrFail($store->owner_id))
            ->getJson('/api/vendor/store')
            ->assertOk()
            ->assertJsonPath('data.logo', null)
            ->assertJsonPath('data.initials', $initials);
    })->with([
        'two words' => ['Acme Goods', 'AG'],
        'one word' => ['nile', 'N'],
        'multibyte words' => ["\u{00C9}lan Vital Co", "\u{00C9}V"],
    ]);

    it('does not queue cleanup when removing a store without a logo', function () {
        Queue::fake();
        $store = Store::factory()->pending()->create(['logo_object_key' => null]);

        $this->actingAs(User::findOrFail($store->owner_id))->deleteJson('/api/vendor/store/logo')->assertOk();

        Queue::assertNothingPushed();
    });

    it('leaves no folder behind when the store is deleted while its logo is processed', function () {
        $store = Store::factory()->pending()->create();
        Store::query()->whereKey($store->id)->delete();

        expect(fn () => app(UpdateStoreLogo::class)->handle($store, UploadedFile::fake()->image('logo.png', 300, 200)))
            ->toThrow(ModelNotFoundException::class);

        Storage::disk('images')->assertMissing("stores/{$store->id}");
    });

    it('returns 403 when a suspended store tries to change its logo', function () {
        $store = Store::factory()->suspended()->create();

        $this->actingAs(User::findOrFail($store->owner_id))
            ->post('/api/vendor/store/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 200)])
            ->assertForbidden()
            ->assertJsonPath('code', 'STORE_NOT_WRITABLE');
    });

    it('returns 403 when a user without a store tries to upload a logo', function () {
        $this->actingAs(User::factory()->create())
            ->post('/api/vendor/store/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 200)])
            ->assertForbidden();
    });
});
