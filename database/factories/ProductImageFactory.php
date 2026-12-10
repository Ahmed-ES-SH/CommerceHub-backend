<?php

namespace Database\Factories;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProductImage>
 */
#[UseModel(ProductImage::class)]
class ProductImageFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'store_id' => fn (array $attributes) => Product::query()->whereKey($attributes['product_id'])->value('store_id'),
            'object_key' => fn (array $attributes) => "products/{$attributes['store_id']}/".Str::uuid(),
            'alt_text' => fake()->sentence(3),
            'width' => 1600,
            'height' => 1200,
            'sort_order' => 0,
        ];
    }
}
