<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Category */
class CategoryTreeResource extends JsonResource
{
    /** @return array{id: int, slug: string, name: string, children: array<int, array{id: int, slug: string, name: string}>} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'children' => $this->children->map(fn (Category $category): array => [
                'id' => $category->id,
                'slug' => $category->slug,
                'name' => $category->name,
            ])->all(),
        ];
    }
}
