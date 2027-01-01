<?php

namespace App\Domain\Demo\Actions;

use App\Domain\Catalog\Actions\CreateProduct;
use App\Domain\Catalog\Actions\NominateProduct;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Demo\Data\DemoRestoration;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Support\StoredImage;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Lists the sample products the way a seller does: each with its options, their first stock and its
 * photos, and one of them with a request to be featured. The units the sample orders will take are
 * part of the first stock, so that each option ends at the stock its data names.
 */
class SeedDemoProducts
{
    public function __construct(
        private readonly CreateProduct $createProduct,
        private readonly NominateProduct $nominateProduct,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $products  as in the data file
     * @param  array<string, list<StoredImage>>  $photos  by product slug
     * @param  array<string, int>  $unitsSold  by SKU, what the sample orders keep
     * @return Collection<string, ProductVariant> by SKU, each with its product
     */
    public function handle(DemoRestoration $demo, array $products, array $photos, array $unitsSold): Collection
    {
        $variants = new Collection;

        foreach ($products as $position => $listing) {
            $product = $this->createProduct->handle($demo->store, [
                'name' => $listing['name'],
                'slug' => $listing['slug'],
                'description' => $listing['description'],
                'category_id' => $demo->categoryIds[$listing['category']],
                'status' => ProductStatus::Active->value,
                'variants' => $this->optionsWithFirstStock($listing['variants'], $unitsSold),
            ], $demo->people['vendor']);

            $this->addPhotos($product, $listing['photos'], $photos[$listing['slug']]);
            $this->date($product, $demo->stockedAt()->addMinutes($position));

            if (isset($listing['featured_requested_days_ago'])) {
                $this->requestFeaturing($product, $demo->now->subDays($listing['featured_requested_days_ago']));
            }

            foreach ($product->variants as $variant) {
                $variants->put($variant->sku, $variant->setRelation('product', $product));
            }
        }

        return $variants;
    }

    /**
     * @param  list<array<string, mixed>>  $options
     * @param  array<string, int>  $unitsSold
     * @return list<array<string, mixed>>
     */
    private function optionsWithFirstStock(array $options, array $unitsSold): array
    {
        return array_map(fn (array $option, int $position): array => [
            ...$option,
            'on_hand' => $option['on_hand'] + ($unitsSold[$option['sku']] ?? 0),
            'position' => $position,
        ], $options, array_keys($options));
    }

    /**
     * @param  list<array{alt: string}>  $photos
     * @param  list<StoredImage>  $files  in the same order
     */
    private function addPhotos(Product $product, array $photos, array $files): void
    {
        foreach ($photos as $position => $photo) {
            $product->images()->create([
                'store_id' => $product->store_id,
                'object_key' => $files[$position]->objectKey,
                'alt_text' => $photo['alt'],
                'width' => $files[$position]->width,
                'height' => $files[$position]->height,
                'sort_order' => $position + 1,
            ]);
        }
    }

    private function date(Product $product, CarbonImmutable $listedAt): void
    {
        $dates = ['created_at' => $listedAt, 'updated_at' => $listedAt];

        Product::query()->whereKey($product->id)->update($dates);
        ProductVariant::query()->where('product_id', $product->id)->update($dates);
        InventoryMovement::query()->whereIn('variant_id', $product->variants->modelKeys())->update(['created_at' => $listedAt]);
    }

    private function requestFeaturing(Product $product, CarbonImmutable $requestedAt): void
    {
        $this->nominateProduct->handle($product);

        Product::query()->whereKey($product->id)->update(['featured_nominated_at' => $requestedAt, 'updated_at' => $requestedAt]);
    }
}
