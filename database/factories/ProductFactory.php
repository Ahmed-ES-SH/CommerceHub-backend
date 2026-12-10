<?php

namespace Database\Factories;

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Stores\Models\Store;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Product>
 */
#[UseModel(Product::class)]
class ProductFactory extends Factory
{
    /**
     * Define the model's default state: a draft product in a level-2 category.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = Str::title(fake()->unique()->words(3, true));

        return [
            'store_id' => Store::factory(),
            'category_id' => Category::factory()->subcategory(),
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'description' => fake()->sentence(),
            'status' => ProductStatus::Draft,
        ];
    }

    public function active(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductStatus::Active,
            'archived_at' => null,
        ]);
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductStatus::Archived,
            'archived_at' => now(),
        ]);
    }

    /**
     * A product approved for the featured rail.
     */
    public function featured(?CarbonInterface $featuredAt = null): static
    {
        return $this->state(fn (array $attributes) => [
            'featured_status' => FeaturedStatus::Approved,
            'featured_at' => $featuredAt ?? now(),
        ]);
    }

    /**
     * A product nominated for featuring, waiting for admin review.
     */
    public function nominated(): static
    {
        return $this->state(fn (array $attributes) => [
            'featured_status' => FeaturedStatus::Nominated,
            'featured_nominated_at' => now(),
            'featured_at' => null,
        ]);
    }
}
