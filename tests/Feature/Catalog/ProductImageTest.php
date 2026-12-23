<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\DeleteStoredObjects;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * Product images (US-CAT-02 AC4, FR-013): content-checked uploads re-encoded to WebP at three
 * widths, never owned by a variant, and stored files deleted only once the change commits.
 */

/**
 * A real JPEG of the given size, with an APP1 Exif segment spliced in after the SOI marker.
 */
function productImageJpegWithExif(int $width, int $height): string
{
    $jpeg = UploadedFile::fake()->image('photo.jpg', $width, $height)->get();
    $tiffHeader = "MM\x00\x2A\x00\x00\x00\x08\x00\x00\x00\x00\x00\x00";
    $exif = "Exif\x00\x00".$tiffHeader.'GPS 52.5200N 13.4050E';

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

describe('US3 AC4 FR-013 product images', function () {
    it('rejects non-images, oversized images, and disguised files with 422', function (UploadedFile $image) {
        $product = Product::factory()->create();

        $this->actingAs(User::findOrFail($product->store->owner_id))
            ->post("/api/vendor/products/{$product->id}/images", ['image' => $image])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('image');

        expect($product->images()->count())->toBe(0)
            ->and(Storage::disk('images')->allFiles())->toBe([]);
    })->with([
        'text file' => fn () => UploadedFile::fake()->createWithContent('document.pdf', 'not an image'),
        'just over 4 MB' => fn () => UploadedFile::fake()->image('large.jpg', 600, 400)->size(4097),
        'disguised text file' => fn () => UploadedFile::fake()->createWithContent('photo.jpg', 'not an image'),
    ]);

    it('accepts an image of exactly 4 MB', function () {
        $product = Product::factory()->create();

        $this->actingAs(User::findOrFail($product->store->owner_id))
            ->post("/api/vendor/products/{$product->id}/images", ['image' => UploadedFile::fake()->image('large.jpg', 600, 400)->size(4096)])
            ->assertCreated();
    });

    it('stores a valid image in three WebP sizes under a products/{store}/{uuid} key', function () {
        $product = Product::factory()->create();

        $response = $this->actingAs(User::findOrFail($product->store->owner_id))
            ->post("/api/vendor/products/{$product->id}/images", [
                'image' => UploadedFile::fake()->image('photo.jpg', 1200, 900),
                'alt_text' => 'A red hoodie',
            ])
            ->assertCreated()
            ->assertJsonPath('data.width', 1200)
            ->assertJsonPath('data.height', 900)
            ->assertJsonPath('data.alt_text', 'A red hoodie')
            ->assertJsonStructure(['data' => ['id', 'key', 'urls', 'width', 'height', 'alt_text', 'sort_order']]);
        expect($response->json('data.id'))->toBe($product->images()->sole()->id);

        $key = $response->json('data.key');
        expect($key)->toMatch('/^products\/'.$product->store_id.'\/[0-9a-f-]{36}$/');

        foreach ([400, 800, 1600] as $width) {
            $path = "{$key}_{$width}.webp";
            Storage::disk('images')->assertExists($path);
            expect($response->json("data.urls.{$width}"))->toBe(Storage::disk('images')->url($path));
        }

        expect(Storage::disk('images')->allFiles())->toHaveCount(3);
        $this->assertDatabaseHas('product_images', [
            'product_id' => $product->id,
            'object_key' => $key,
            'alt_text' => 'A red hoodie',
            'width' => 1200,
            'height' => 900,
            'variant_id' => null,
        ]);
    });

    it('strips EXIF and GPS metadata from the stored renditions', function () {
        $source = productImageJpegWithExif(1200, 900);
        expect($source)->toContain('Exif')->toContain('GPS');

        $product = Product::factory()->create();

        $response = $this->actingAs(User::findOrFail($product->store->owner_id))
            ->post("/api/vendor/products/{$product->id}/images", [
                'image' => UploadedFile::fake()->createWithContent('photo.jpg', $source),
            ])
            ->assertCreated();

        $key = $response->json('data.key');

        foreach ([400, 800, 1600] as $width) {
            expect(Storage::disk('images')->get("{$key}_{$width}.webp"))
                ->not->toContain('Exif')
                ->not->toContain('GPS');
        }
    });

    it('rejects a variant_id with 422 and never stores one', function () {
        $product = Product::factory()->create();

        $this->actingAs(User::findOrFail($product->store->owner_id))
            ->post("/api/vendor/products/{$product->id}/images", [
                'image' => UploadedFile::fake()->image('photo.jpg', 600, 400),
                'variant_id' => 1,
            ])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('variant_id');

        expect($product->images()->count())->toBe(0)
            ->and(DB::table('product_images')->whereNotNull('variant_id')->exists())->toBeFalse()
            ->and(Storage::disk('images')->allFiles())->toBe([]);
    });

    it('updates alt_text and sort_order', function () {
        $product = Product::factory()->create();
        $image = ProductImage::factory()->for($product)->create([
            'alt_text' => 'Old alt text',
            'sort_order' => 0,
        ]);

        $this->actingAs(User::findOrFail($product->store->owner_id))
            ->patchJson("/api/vendor/products/{$product->id}/images/{$image->id}", [
                'alt_text' => 'A blue shirt',
                'sort_order' => 3,
            ])
            ->assertOk()
            ->assertJsonPath('data.alt_text', 'A blue shirt')
            ->assertJsonPath('data.sort_order', 3);

        expect($image->refresh())
            ->alt_text->toBe('A blue shirt')
            ->sort_order->toBe(3);
    });

    it('returns 404 for another store\'s product', function () {
        $product = Product::factory()->create();
        $image = ProductImage::factory()->for($product)->create(['alt_text' => 'Mine']);
        $otherProduct = Product::factory()->create();

        $this->actingAs(User::findOrFail($product->store->owner_id))
            ->patchJson("/api/vendor/products/{$product->id}/images/{$image->id}", ['alt_text' => 'Mine updated'])
            ->assertOk();

        $this->patchJson("/api/vendor/products/{$otherProduct->id}/images/{$image->id}", ['alt_text' => 'Taken over'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($image->refresh()->alt_text)->toBe('Mine updated');
    });

    it('returns 404 for another store\'s image', function () {
        $product = Product::factory()->create();
        $image = ProductImage::factory()->for($product)->create(['alt_text' => 'Mine']);
        $otherImage = ProductImage::factory()->create(['alt_text' => 'Theirs']);

        $this->actingAs(User::findOrFail($product->store->owner_id))
            ->patchJson("/api/vendor/products/{$product->id}/images/{$image->id}", ['alt_text' => 'Mine updated'])
            ->assertOk();

        $this->patchJson("/api/vendor/products/{$product->id}/images/{$otherImage->id}", ['alt_text' => 'Taken over'])
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($image->refresh()->alt_text)->toBe('Mine updated')
            ->and($otherImage->refresh()->alt_text)->toBe('Theirs');
    });

    it('deletes the image row and queues its files for deletion after commit', function () {
        $product = Product::factory()->create();
        $image = ProductImage::factory()->for($product)->create();
        $paths = ImageProcessor::productImagePaths($image->object_key);

        foreach ($paths as $path) {
            Storage::disk('images')->put($path, 'webp bytes');
        }

        Queue::fake();

        $this->actingAs(User::findOrFail($product->store->owner_id))
            ->deleteJson("/api/vendor/products/{$product->id}/images/{$image->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('product_images', ['id' => $image->id]);
        Queue::assertPushed(
            DeleteStoredObjects::class,
            fn (DeleteStoredObjects $job): bool => $job->paths === $paths,
        );

        foreach ($paths as $path) {
            Storage::disk('images')->assertExists($path);
        }

        Queue::pushed(DeleteStoredObjects::class)->sole()->handle();

        foreach ($paths as $path) {
            Storage::disk('images')->assertMissing($path);
        }
    });

    it('accepts eight images and rejects the ninth', function () {
        $product = Product::factory()->create();
        $owner = User::findOrFail($product->store->owner_id);

        for ($index = 0; $index < 8; $index++) {
            $this->actingAs($owner)
                ->post("/api/vendor/products/{$product->id}/images", ['image' => UploadedFile::fake()->image('photo.jpg', 600, 400)])
                ->assertCreated();
        }

        $filesBefore = Storage::disk('images')->allFiles();

        $this->actingAs($owner)
            ->post("/api/vendor/products/{$product->id}/images", ['image' => UploadedFile::fake()->image('photo.jpg', 600, 400)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('image');

        expect($product->images()->count())->toBe(8)
            ->and(Storage::disk('images')->allFiles())->toEqual($filesBefore);
        $this->assertDatabaseCount('product_images', 8);
    });

    it('does not count the images of another product', function () {
        $store = Store::factory()->active()->create();
        $product = Product::factory()->for($store)->create();
        $otherProduct = Product::factory()->for($store)->create();
        $owner = User::findOrFail($store->owner_id);

        for ($index = 0; $index < 8; $index++) {
            $this->actingAs($owner)
                ->post("/api/vendor/products/{$product->id}/images", ['image' => UploadedFile::fake()->image('photo.jpg', 600, 400)])
                ->assertCreated();
        }

        $this->actingAs($owner)
            ->post("/api/vendor/products/{$product->id}/images", ['image' => UploadedFile::fake()->image('photo.jpg', 600, 400)])
            ->assertStatus(422)
            ->assertJsonValidationErrors('image');

        $this->actingAs($owner)
            ->post("/api/vendor/products/{$otherProduct->id}/images", ['image' => UploadedFile::fake()->image('photo.jpg', 600, 400)])
            ->assertCreated();

        expect($product->images()->count())->toBe(8)
            ->and($otherProduct->images()->count())->toBe(1);
    });
});
