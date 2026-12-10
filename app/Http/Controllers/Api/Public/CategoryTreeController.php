<?php

namespace App\Http\Controllers\Api\Public;

use App\Domain\Catalog\Models\Category;
use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryTreeResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class CategoryTreeController extends Controller
{
    public function __invoke(): AnonymousResourceCollection
    {
        $categories = Category::query()->whereNull('parent_id')->where('is_active', true)
            ->with(['children' => fn ($query) => $query->where('is_active', true)->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')->orderBy('name')->get();

        return CategoryTreeResource::collection($categories);
    }
}
