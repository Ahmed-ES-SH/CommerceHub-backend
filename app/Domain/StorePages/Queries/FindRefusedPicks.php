<?php

namespace App\Domain\StorePages\Queries;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\StorePages\Support\SectionPicks;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Finds the picks a draft may not take: a new pick is a product or a photo of this store, whatever
 * the product's status, or a subcategory, active or not. A pick the page already has is always
 * allowed, so one that was deleted since never blocks a save.
 */
class FindRefusedPicks
{
    /**
     * @param  list<array{id: string, type: string, props: array<string, mixed>}>  $sections  in the stored form
     * @return array<string, string> error key => message, the same for another store's and a missing one
     */
    public function handle(Store $store, array $sections, SectionPicks $alreadyOnPage): array
    {
        $allowed = $this->allowedPicks($store, SectionPicks::fromSections($sections), $alreadyOnPage);
        $refused = [];

        foreach ($sections as $position => $section) {
            foreach (Arr::dot($section['props']) as $field => $picked) {
                $prop = Str::before($field, '.');

                if (isset($allowed[$prop]) && ! in_array($picked, $allowed[$prop], true)) {
                    $key = "sections.{$position}.props.{$field}";
                    $refused[$key] = __('validation.exists', ['attribute' => $key]);
                }
            }
        }

        return $refused;
    }

    /**
     * Always three queries, however many picks there are.
     *
     * @return array<string, list<int|string>> prop => the values it may hold
     */
    private function allowedPicks(Store $store, SectionPicks $sent, SectionPicks $alreadyOnPage): array
    {
        return [
            'product_ids' => [
                ...$alreadyOnPage->productIds,
                ...$store->products()->whereKey($sent->productIds)->pluck('id'),
            ],
            'category_ids' => [
                ...$alreadyOnPage->categoryIds,
                ...Category::query()->whereNotNull('parent_id')->whereKey($sent->categoryIds)->pluck('id'),
            ],
            'image_key' => [
                ...$alreadyOnPage->imageKeys,
                ...ProductImage::query()->where('store_id', $store->id)->whereIn('object_key', $sent->imageKeys)->pluck('object_key'),
            ],
        ];
    }
}
