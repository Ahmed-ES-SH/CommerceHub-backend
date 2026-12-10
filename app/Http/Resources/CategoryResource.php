<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Category */
class CategoryResource extends JsonResource
{
    /** @return array{id: int, parent_id: ?int, name: string, slug: string, sort_order: int, is_active: bool, children?: array<int, array<string, mixed>>} */
    public function toArray(Request $request): array
    {
        $category = [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name' => $this->name,
            'slug' => $this->slug,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
        ];

        if ($this->resource->relationLoaded('children')) {
            $category['children'] = self::collection($this->children)->resolve($request);
        }

        return $category;
    }
}
