<?php

namespace App\Http\Resources;

use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Store */
class StoreCardResource extends JsonResource
{
    /**
     * @return array{id: int, slug: string, name: string, description: ?string, logo: array{urls: object}|null, initials: string, theme: object, product_count?: int}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'description' => $this->description,
            'logo' => $this->logo_object_key === null ? null : [
                'urls' => (object) $this->logoUrls(),
            ],
            'initials' => $this->initials(),
            'theme' => (object) $this->theme,
            'product_count' => $this->whenCounted('products', fn (mixed $count): int => (int) $count),
        ];
    }
}
