<?php

namespace App\Http\Resources;

use App\Domain\Stores\Models\Store;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Store */
class StorefrontResource extends JsonResource
{
    /**
     * @return array{store: array{id: int, slug: string, name: string, description: ?string, logo: array{urls: object}|null, initials: string, theme: mixed}, page: array{sections: array<int, mixed>, published_at: ?string}}
     */
    public function toArray(Request $request): array
    {
        $page = $this->resource->relationLoaded('page') ? $this->page : null;
        $store = StoreCardResource::make($this->resource)->resolve($request);

        return [
            'store' => array_merge($store, ['theme' => $this->theme]),
            'page' => [
                'sections' => $page?->published_sections ?? [],
                'published_at' => $page?->published_at?->toIso8601String(),
            ],
        ];
    }
}
