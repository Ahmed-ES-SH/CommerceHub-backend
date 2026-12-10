<?php

namespace App\Support;

/**
 * An image written by ImageProcessor: its base object key (files are `{key}_{size}.webp`) and the
 * source's dimensions after auto-orientation.
 */
final readonly class StoredImage
{
    public function __construct(
        public string $objectKey,
        public int $width,
        public int $height,
    ) {}
}
