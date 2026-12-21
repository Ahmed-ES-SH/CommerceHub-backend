<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Category */
class CategoryResource extends JsonResource
{
    /** @return array{id: int, parent_id: ?int, name: string, name_ar: string, slug: string, sort_order: int, is_active: bool, product_count?: int, has_products?: bool, children?: array<int, array<string, mixed>>} */
    public function toArray(Request $request): array
    {
        $category = [
            'id' => $this->id,
            'parent_id' => $this->parent_id,
            'name' => $this->name,
            'name_ar' => $this->name_ar,
            'slug' => $this->slug,
            'sort_order' => $this->sort_order,
            'is_active' => $this->is_active,
        ];

        if (array_key_exists('products_exists', $this->resource->getAttributes())) {
            $category['product_count'] = (int) $this->product_count;
            $category['has_products'] = (bool) $this->products_exists;
        }

        if ($this->resource->relationLoaded('children')) {
            $category['children'] = self::collection($this->children)->resolve($request);

            if (array_key_exists('product_count', $category)) {
                $category['product_count'] += (int) $this->children->sum('product_count');
            }
        }

        return $category;
    }
}
