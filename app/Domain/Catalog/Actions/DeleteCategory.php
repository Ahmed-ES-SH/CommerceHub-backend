<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Models\Category;
use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Support\Facades\DB;

class DeleteCategory
{
    public function handle(Category $category): void
    {
        DB::transaction(function () use ($category): void {
            $category = Category::query()->lockForUpdate()->findOrFail($category->id);

            if ($category->products()->exists() || $category->children()->exists()) {
                throw new ApiException(ErrorCode::CategoryInUse, 'Categories with products or child categories cannot be deleted. Deactivate the category instead.');
            }

            $category->delete();
        });
    }
}
