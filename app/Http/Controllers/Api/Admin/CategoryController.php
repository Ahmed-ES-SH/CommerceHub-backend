<?php

namespace App\Http\Controllers\Api\Admin;

use App\Domain\Catalog\Actions\DeleteCategory;
use App\Domain\Catalog\Actions\SaveCategory;
use App\Domain\Catalog\Models\Category;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreCategoryRequest;
use App\Http\Requests\Admin\UpdateCategoryRequest;
use App\Http\Resources\CategoryResource;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

#[Group('Admin', weight: 4)]
class CategoryController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        $categories = Category::query()
            ->withUsage()
            ->whereNull('parent_id')
            ->with(['children' => fn ($query) => $query->withUsage()->orderBy('sort_order')->orderBy('id')])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return CategoryResource::collection($categories);
    }

    public function store(StoreCategoryRequest $request, SaveCategory $saveCategory): JsonResponse
    {
        return (new CategoryResource($saveCategory->handle($request->validated())))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(UpdateCategoryRequest $request, int $category, SaveCategory $saveCategory): CategoryResource
    {
        $model = Category::query()->findOrFail($category);

        return new CategoryResource($saveCategory->handle($request->validated(), $model));
    }

    public function destroy(int $category, DeleteCategory $deleteCategory): Response
    {
        $model = Category::query()->findOrFail($category);
        $deleteCategory->handle($model);

        return response()->noContent();
    }
}
