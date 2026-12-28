<?php

namespace App\Domain\StorePages\Queries;

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\StorePages\Data\PageGoods;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\StorePages\Support\PageLimits;
use App\Domain\StorePages\Support\SectionPicks;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Loads the products, photos and categories of a store's landing page, with a number of queries that
 * doesn't grow with them or with the sections. Every lookup stays inside the store, picks included.
 */
class LoadPageGoods
{
    /** The builder's goods. The published page's picks count too: discarding brings them back. */
    public function forSeller(Store $store, StorePage $page): PageGoods
    {
        $picks = SectionPicks::fromSections([...$page->draft_sections, ...$page->published_sections]);

        return $this->load($store, $picks, forShoppers: false);
    }

    /** The public page's goods: only what the published page uses. */
    public function forShoppers(Store $store): PageGoods
    {
        $picks = SectionPicks::fromSections($store->page?->published_sections ?? []);

        return $this->load($store, $picks, forShoppers: true);
    }

    private function load(Store $store, SectionPicks $picks, bool $forShoppers): PageGoods
    {
        $products = $this->products($store, $picks->productIds);
        $photos = $this->photos($store, $products, $picks->imageKeys);
        $productIdsByCategory = $products->groupBy('category_id')
            ->map(fn (Collection $inCategory): array => $inCategory->pluck('id')->all());
        [$categories, $unusedCategories] = $this->categories($productIdsByCategory, $picks->categoryIds);

        return new PageGoods(
            forShoppers: $forShoppers,
            products: $products,
            photos: $forShoppers ? $photos->whereIn('object_key', $picks->imageKeys)->values() : $photos,
            categories: $categories,
            productIdsByCategory: $productIdsByCategory,
            hiddenProducts: $forShoppers ? collect() : $this->hiddenProducts($store, $picks->productIds),
            unusedCategories: $forShoppers ? collect() : $unusedCategories,
        );
    }

    /**
     * The newest active products and the picked active ones, newest first.
     *
     * @param  list<int>  $pickedIds
     * @return Collection<int, Product>
     */
    private function products(Store $store, array $pickedIds): Collection
    {
        $newestIds = $store->products()
            ->where('status', ProductStatus::Active)
            ->orderByDesc('id')
            ->limit(PageLimits::MAX_NEWEST_PRODUCTS)
            ->select('id');

        return $store->products()
            ->where('status', ProductStatus::Active)
            ->where(fn (Builder $query) => $query->whereIn('id', $newestIds)->orWhereIn('id', $pickedIds))
            ->withCardRelations()
            ->orderByDesc('id')
            ->get()
            ->toBase();
    }

    /**
     * The photos of the listed products, then the used photos of other products: a photo shows as
     * long as it exists, whatever the status of its product.
     *
     * @param  Collection<int, Product>  $products
     * @param  list<string>  $usedKeys
     * @return Collection<int, ProductImage>
     */
    private function photos(Store $store, Collection $products, array $usedKeys): Collection
    {
        $listed = $products->flatMap(fn (Product $product) => $product->images->each->setRelation('product', $product));

        $ofOtherProducts = ProductImage::query()
            ->where('store_id', $store->id)
            ->whereIn('object_key', array_diff($usedKeys, $listed->pluck('object_key')->all()))
            ->with('product:id,name,status')
            ->orderByDesc('product_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $listed->concat($ofOtherProducts);
    }

    /**
     * The categories of the listed products, and the picked ones that aren't among them, both in the
     * order of the platform's category tree. An inactive category, or one under an inactive parent,
     * is never listed.
     *
     * @param  Collection<int, list<int>>  $productIdsByCategory
     * @param  list<int>  $pickedIds
     * @return array{Collection<int, Category>, Collection<int, Category>}
     */
    private function categories(Collection $productIdsByCategory, array $pickedIds): array
    {
        $roots = Category::query()
            ->whereNull('parent_id')
            ->with(['children' => fn (HasMany $children) => $children->orderBy('sort_order')->orderBy('name')])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $listed = collect();
        $unused = collect();

        foreach ($roots as $root) {
            foreach ([$root, ...$root->children] as $category) {
                if ($root->is_active && $category->is_active && $productIdsByCategory->has($category->id)) {
                    $listed->push($category);
                } elseif (in_array($category->id, $pickedIds, true)) {
                    $unused->push($category);
                }
            }
        }

        return [$listed, $unused];
    }

    /**
     * @param  list<int>  $pickedIds
     * @return Collection<int, Product>
     */
    private function hiddenProducts(Store $store, array $pickedIds): Collection
    {
        return $store->products()
            ->whereIn('id', $pickedIds)
            ->whereNot('status', ProductStatus::Active)
            ->with(['images' => fn (HasMany $images) => $images->orderBy('sort_order')->orderBy('id')])
            ->orderByDesc('id')
            ->get()
            ->toBase();
    }
}
