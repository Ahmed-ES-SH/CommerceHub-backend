<?php

namespace App\Support;

use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Encoders\WebpEncoder;
use Intervention\Image\Exceptions\ImageException;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageInterface;

/**
 * Turns an uploaded file or raw bytes into WebP renditions on the images disk (FR-009, FR-013,
 * research R11). The type is checked by content, never by file name; re-encoding drops EXIF/GPS
 * metadata. Products get one file per width, logos one file per bounding box.
 */
class ImageProcessor
{
    /**
     * Types accepted by content (research R11).
     */
    private const array AcceptedMimeTypes = ['image/jpeg', 'image/png', 'image/webp'];

    private const int WebpQuality = 82;

    private readonly ImageManager $imageManager;

    public function __construct()
    {
        $this->imageManager = new ImageManager(extension_loaded('imagick') ? ImagickDriver::class : GdDriver::class);
    }

    /**
     * @throws ValidationException when the file is not an accepted image or is too large
     */
    public function storeProductImage(UploadedFile|string $image, int $storeId): StoredImage
    {
        $decoded = $this->decode($image, 'image', config('commerce.image.max_kb.product'));
        $objectKey = self::productImageDirectory($storeId).'/'.Str::uuid()->toString();

        foreach (config('commerce.image.product_sizes') as $width) {
            $this->put($objectKey, $width, (clone $decoded)->scaleDown(width: $width));
        }

        return new StoredImage($objectKey, $decoded->width(), $decoded->height());
    }

    /**
     * @throws ValidationException when the file is not an accepted image or is too large
     */
    public function storeStoreLogo(UploadedFile|string $image, int $storeId): StoredImage
    {
        $decoded = $this->decode($image, 'logo', config('commerce.image.max_kb.logo'));
        $objectKey = self::logoDirectory($storeId).'/'.Str::uuid()->toString();

        foreach (config('commerce.image.logo_sizes') as $box) {
            $this->put($objectKey, $box, (clone $decoded)->scaleDown(width: $box, height: $box));
        }

        return new StoredImage($objectKey, $decoded->width(), $decoded->height());
    }

    /**
     * The folders that hold every file of one store on the images disk: its logos and its product
     * images.
     *
     * @return array{string, string}
     */
    public static function storeDirectories(int $storeId): array
    {
        return [self::logoDirectory($storeId), self::productImageDirectory($storeId)];
    }

    /**
     * @return list<string>
     */
    public static function productImagePaths(string $objectKey): array
    {
        return self::pathsFor($objectKey, config('commerce.image.product_sizes'));
    }

    /**
     * @return list<string>
     */
    public static function logoPaths(string $objectKey): array
    {
        return self::pathsFor($objectKey, config('commerce.image.logo_sizes'));
    }

    private static function logoDirectory(int $storeId): string
    {
        return 'stores/'.$storeId;
    }

    private static function productImageDirectory(int $storeId): string
    {
        return 'products/'.$storeId;
    }

    /**
     * @param  list<int>  $sizes
     * @return list<string>
     */
    private static function pathsFor(string $objectKey, array $sizes): array
    {
        return array_map(fn (int $size) => "{$objectKey}_{$size}.webp", $sizes);
    }

    /**
     * @throws ValidationException
     */
    private function decode(UploadedFile|string $image, string $field, int $maxKilobytes): ImageInterface
    {
        $bytes = $image instanceof UploadedFile ? (string) $image->get() : $image;
        $size = $image instanceof UploadedFile ? (int) $image->getSize() : strlen($bytes);

        if ($size > $maxKilobytes * 1024) {
            throw ValidationException::withMessages([$field => "The {$field} may not be larger than {$maxKilobytes} kilobytes."]);
        }

        if (! in_array((new finfo(FILEINFO_MIME_TYPE))->buffer($bytes), self::AcceptedMimeTypes, true)) {
            throw ValidationException::withMessages([$field => "The {$field} must be a JPEG, PNG or WebP image."]);
        }

        $this->ensurePixelCountWithinLimit($bytes, $field);

        try {
            return $this->imageManager->decodeBinary($bytes);
        } catch (ImageException) {
            throw ValidationException::withMessages([$field => "The {$field} could not be read as an image."]);
        }
    }

    /**
     * Reads the declared dimensions from the header before decoding: a small, highly compressed
     * file can declare enough pixels to exhaust the worker's memory once decoded.
     *
     * @throws ValidationException
     */
    private function ensurePixelCountWithinLimit(string $bytes, string $field): void
    {
        $dimensions = getimagesizefromstring($bytes);

        if ($dimensions === false) {
            throw ValidationException::withMessages([$field => "The {$field} could not be read as an image."]);
        }

        $maxPixels = config('commerce.image.max_pixels');

        if ($maxPixels < $dimensions[0] * $dimensions[1]) {
            throw ValidationException::withMessages([$field => "The {$field} may not have more than {$maxPixels} pixels."]);
        }
    }

    private function put(string $objectKey, int $size, ImageInterface $rendition): void
    {
        $encoded = $rendition->encode(new WebpEncoder(quality: self::WebpQuality, strip: true));

        Storage::disk(config('commerce.image.disk'))->put("{$objectKey}_{$size}.webp", (string) $encoded);
    }
}
