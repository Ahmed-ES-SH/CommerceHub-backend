<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Category;
use Illuminate\Support\Facades\DB;

class SaveCategory
{
    /** @param array{name?: string, name_ar?: string, slug?: string, parent_id?: int|null, sort_order?: int, is_active?: bool} $attributes */
    public function handle(array $attributes, ?Category $category = null): Category
    {
        return DB::transaction(function () use ($attributes, $category): Category {
            $category ??= new Category;
            $category->fill($attributes);

            $changesPlace = ! $category->exists || $category->isDirty('parent_id');

            if ($changesPlace && ! array_key_exists('sort_order', $attributes)) {
                $category->sort_order = 1 + (int) Category::query()->where('parent_id', $category->parent_id)->max('sort_order');
            }

            $category->save();

            return $category->refresh();
        });
    }
}
