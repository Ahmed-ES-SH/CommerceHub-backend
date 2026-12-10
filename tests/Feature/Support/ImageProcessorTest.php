<?php

use App\Support\ImageProcessor;
use App\Support\StoredImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
 * Product images and store logos (FR-009, FR-013, research R11): content-checked, re-encoded to
 * WebP in the configured sizes without metadata, stored under keys the schema CHECKs accept.
 */

/**
 * A real JPEG of the given size, with an APP1 Exif segment spliced in after the SOI marker.
 */
function jpegWithExif(int $width, int $height): string
{
    $jpeg = UploadedFile::fake()->image('photo.jpg', $width, $height)->get();
    $tiffHeader = "MM\x00\x2A\x00\x00\x00\x08\x00\x00\x00\x00\x00\x00";
    $exif = "Exif\x00\x00".$tiffHeader.'GPS 52.5200N 13.4050E';

    return substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
}

function webpBytes(int $width, int $height): string
{
    $canvas = imagecreatetruecolor($width, $height);
    ob_start();
    imagewebp($canvas);

    return (string) ob_get_clean();
}

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

describe('FR-009 product images', function () {
    it('re-encodes a JPEG to WebP at each configured width under a products/{store}/{uuid} key', function () {
        $stored = app(ImageProcessor::class)->storeProductImage(UploadedFile::fake()->image('photo.jpg', 2000, 1500), storeId: 42);

        expect($stored->objectKey)->toMatch('/^products\/42\/[0-9a-f-]{36}$/')
            ->and([$stored->width, $stored->height])->toBe([2000, 1500]);
        foreach ([400 => 300, 800 => 600, 1600 => 1200] as $width => $height) {
            $file = Storage::disk('images')->get("{$stored->objectKey}_{$width}.webp");
            expect(getimagesizefromstring($file))
                ->{0}->toBe($width)
                ->{1}->toBe($height)
                ->mime->toBe('image/webp');
        }
    });

    it('never upscales a small image', function () {
        $stored = app(ImageProcessor::class)->storeProductImage(UploadedFile::fake()->image('small.png', 300, 200), storeId: 1);

        expect(getimagesizefromstring(Storage::disk('images')->get("{$stored->objectKey}_1600.webp")))
            ->{0}->toBe(300)
            ->{1}->toBe(200);
    });

    it('accepts PNG and WebP by content, whatever the file is called', function (string $bytes) {
        $stored = app(ImageProcessor::class)->storeProductImage(UploadedFile::fake()->createWithContent('upload.jpg', $bytes), storeId: 1);

        Storage::disk('images')->assertExists("{$stored->objectKey}_400.webp");
    })->with([
        'png' => fn () => UploadedFile::fake()->image('a.png', 500, 500)->get(),
        'webp' => fn () => webpBytes(500, 500),
    ]);

    it('accepts raw image bytes', function () {
        $stored = app(ImageProcessor::class)->storeProductImage(webpBytes(500, 400), storeId: 7);

        expect($stored->objectKey)->toStartWith('products/7/')
            ->and([$stored->width, $stored->height])->toBe([500, 400]);
    });

    it('removes EXIF and GPS metadata', function () {
        $source = jpegWithExif(800, 600);
        expect($source)->toContain('Exif')->toContain('GPS');

        $stored = app(ImageProcessor::class)->storeProductImage($source, storeId: 1);

        foreach ([400, 800, 1600] as $width) {
            expect(Storage::disk('images')->get("{$stored->objectKey}_{$width}.webp"))
                ->not->toContain('EXIF')
                ->not->toContain('Exif')
                ->not->toContain('GPS');
        }
    });

    it('rejects a file that is not an image, even with an image extension', function () {
        expect(fn () => app(ImageProcessor::class)->storeProductImage(
            UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo "not an image";'),
            storeId: 1,
        ))->toThrow(ValidationException::class);

        expect(Storage::disk('images')->allFiles())->toBe([]);
    });

    it('rejects an image type outside JPEG, PNG and WebP', function () {
        $canvas = imagecreatetruecolor(50, 50);
        ob_start();
        imagegif($canvas);
        $gif = (string) ob_get_clean();

        expect(fn () => app(ImageProcessor::class)->storeProductImage($gif, storeId: 1))
            ->toThrow(ValidationException::class);
    });

    it('accepts an image at the product size limit and rejects one just over it', function (int $kilobytes, bool $isAccepted) {
        config(['commerce.image.max_kb.product' => 2]);
        $upload = UploadedFile::fake()->image('photo.jpg', 400, 400)->size($kilobytes);

        $store = fn () => app(ImageProcessor::class)->storeProductImage($upload, storeId: 1);

        $isAccepted ? expect($store())->toBeInstanceOf(StoredImage::class) : expect($store)->toThrow(ValidationException::class);
    })->with([
        'at the limit' => [2, true],
        'over the limit' => [3, false],
    ]);

    it('accepts an image at the pixel limit and rejects one just over it', function (int $width, bool $isAccepted) {
        config(['commerce.image.max_pixels' => 100 * 100]);
        $upload = UploadedFile::fake()->image('photo.png', $width, 100);

        $store = fn () => app(ImageProcessor::class)->storeProductImage($upload, storeId: 1);

        $isAccepted ? expect($store())->toBeInstanceOf(StoredImage::class) : expect($store)->toThrow(ValidationException::class);
    })->with([
        'at the limit' => [100, true],
        'one column over' => [101, false],
    ]);
});

describe('FR-013 store logos', function () {
    it('fits a logo in each configured box under a stores/{store}/{uuid} key', function () {
        $stored = app(ImageProcessor::class)->storeStoreLogo(UploadedFile::fake()->image('logo.png', 1000, 500), storeId: 9);

        expect($stored->objectKey)->toMatch('/^stores\/9\/[0-9a-f-]{36}$/');
        foreach ([128 => [128, 64], 512 => [512, 256]] as $box => [$width, $height]) {
            expect(getimagesizefromstring(Storage::disk('images')->get("{$stored->objectKey}_{$box}.webp")))
                ->{0}->toBe($width)
                ->{1}->toBe($height);
        }
    });

    it('rejects a logo over the logo size limit', function () {
        config(['commerce.image.max_kb.logo' => 1]);

        expect(fn () => app(ImageProcessor::class)->storeStoreLogo(UploadedFile::fake()->image('logo.png', 400, 400)->size(2), storeId: 1))
            ->toThrow(ValidationException::class);
    });

    it('lists every stored file of a key so they can be deleted', function () {
        expect(ImageProcessor::productImagePaths('products/1/abc'))
            ->toBe(['products/1/abc_400.webp', 'products/1/abc_800.webp', 'products/1/abc_1600.webp'])
            ->and(ImageProcessor::logoPaths('stores/1/abc'))
            ->toBe(['stores/1/abc_128.webp', 'stores/1/abc_512.webp']);
    });
});
