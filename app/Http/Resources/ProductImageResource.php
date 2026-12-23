<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\ProductImage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin ProductImage */
class ProductImageResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $disk = Storage::disk(config('commerce.image.disk'));
        $urls = [];
        foreach (config('commerce.image.product_sizes') as $size) {
            $urls[(string) $size] = $disk->url($this->object_key.'_'.$size.'.webp');
        }

        return [
            'id' => $this->id,
            'key' => $this->object_key,
            'urls' => (object) $urls,
            'width' => $this->width,
            'height' => $this->height,
            'alt_text' => $this->alt_text,
            'sort_order' => $this->sort_order,
        ];
    }
}
