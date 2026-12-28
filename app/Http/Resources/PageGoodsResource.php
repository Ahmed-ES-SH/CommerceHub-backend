<?php

namespace App\Http\Resources;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\StorePages\Data\PageGoods;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The goods of a landing page, for its seller (contracts/vendor.md §The goods) or for shoppers
 * (contracts/public.md `page-data`).
 *
 * @mixin PageGoods
 */
class PageGoodsResource extends JsonResource
{
    /**
     * @return array{products: array<int, mixed>, categories: array<int, array{id: int, slug: string, name: string, name_ar: string, product_ids: list<int>}>, photos: array<int, array{image_key: string, urls: object, width: int, height: int, alt_text: ?string, product_id: int, product_name: ?string}>, hidden_products?: array<int, array{id: int, name: string, status: string, image: array{urls: object, width: int, height: int, alt_text: ?string}|null}>, unused_categories?: array<int, array{id: int, slug: string, name: string, name_ar: string}>}
     */
    public function toArray(Request $request): array
    {
        return [
            'products' => ProductCardResource::collection($this->products)->resolve($request),
            'categories' => $this->categories->map(fn (Category $category): array => [
                ...$this->category($category),
                'product_ids' => $this->productIdsByCategory[$category->id],
            ])->all(),
            'photos' => $this->photos->map(fn (ProductImage $photo): array => $this->photo($photo, $request))->all(),
            'hidden_products' => $this->when(! $this->forShoppers, fn (): array => $this->hiddenProducts
                ->map(fn (Product $product): array => $this->hiddenProduct($product, $request))->all()),
            'unused_categories' => $this->when(! $this->forShoppers, fn (): array => $this->unusedCategories->map($this->category(...))->all()),
        ];
    }

    /** @return array{id: int, name: string, status: string, image: array{urls: object, width: int, height: int, alt_text: ?string}|null} */
    private function hiddenProduct(Product $product, Request $request): array
    {
        return [
            'id' => $product->id,
            'name' => $product->name,
            'status' => $product->status->value,
            'image' => ProductCardResource::image($product->images->first(), $request),
        ];
    }

    /** @return array{id: int, slug: string, name: string, name_ar: string} */
    private function category(Category $category): array
    {
        return [
            'id' => $category->id,
            'slug' => $category->slug,
            'name' => $category->name,
            'name_ar' => $category->name_ar,
        ];
    }

    /** @return array{image_key: string, urls: object, width: int, height: int, alt_text: ?string, product_id: int, product_name: ?string} */
    private function photo(ProductImage $photo, Request $request): array
    {
        $image = ProductImageResource::make($photo)->resolve($request);

        return [
            'image_key' => $image['key'],
            'urls' => $image['urls'],
            'width' => $image['width'],
            'height' => $image['height'],
            'alt_text' => $image['alt_text'],
            'product_id' => $photo->product_id,
            'product_name' => $this->forShoppers ? $photo->product->publicName() : $photo->product->name,
        ];
    }
}
