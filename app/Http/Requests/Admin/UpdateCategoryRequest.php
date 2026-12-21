<?php

namespace App\Http\Requests\Admin;

use App\Domain\Catalog\Models\Category;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateCategoryRequest extends FormRequest
{
    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        $categoryId = (int) $this->route('category');
        $parentId = $this->input('parent_id', Category::query()->whereKey($categoryId)->value('parent_id'));

        return [
            'name' => ['sometimes', 'required', 'string', 'max:100', Rule::unique('categories', 'name')->where('parent_id', $parentId)->ignore($categoryId)],
            'name_ar' => ['sometimes', 'required', 'string', 'max:100', 'regex:/\p{Arabic}/u', Rule::unique('categories', 'name_ar')->where('parent_id', $parentId)->ignore($categoryId)],
            'slug' => ['sometimes', 'required', 'string', 'max:120', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('categories', 'slug')->ignore($categoryId)],
            'parent_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')->whereNull('parent_id'), Rule::notIn([$categoryId]), $this->keepsTwoLevels($categoryId)],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    /** @return list<Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $categoryId = (int) $this->route('category');
            $becomesRoot = $this->exists('parent_id') && $this->input('parent_id') === null;

            if ($becomesRoot && Category::query()->whereKey($categoryId)->whereNotNull('parent_id')->whereHas('products')->exists()) {
                $validator->errors()->add('parent_id', 'A subcategory with products cannot become a top-level category: products attach only to subcategories.');
            }
        }];
    }

    /**
     * A category that has subcategories cannot become a subcategory itself: that would create a
     * third level, which the database rejects (data-model.md `Category.parent_id`).
     */
    private function keepsTwoLevels(int $categoryId): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($categoryId): void {
            if ($value !== null && Category::query()->where('parent_id', $categoryId)->exists()) {
                $fail('A category with subcategories cannot be moved under another category.');
            }
        };
    }
}
