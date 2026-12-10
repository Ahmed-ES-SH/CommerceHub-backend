<?php

namespace Database\Factories;

use App\Domain\Catalog\Enums\VariantStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ProductVariant>
 */
#[UseModel(ProductVariant::class)]
class ProductVariantFactory extends Factory
{
    /**
     * Define the model's default state: the single variant of a simple product, out of stock.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'product_id' => Product::factory(),
            'store_id' => fn (array $attributes) => Product::query()->whereKey($attributes['product_id'])->value('store_id'),
            'sku' => 'SKU-'.Str::upper(Str::random(10)),
            'attributes' => [],
            'options_signature' => '',
            'price_cents' => 2500,
            'on_hand' => 0,
            'reserved' => 0,
            'status' => VariantStatus::Active,
            'position' => 0,
        ];
    }

    public function withStock(int $onHand): static
    {
        return $this->state(fn (array $attributes) => [
            'on_hand' => $onHand,
        ]);
    }

    /**
     * An archived variant, no longer sellable.
     */
    public function archived(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => VariantStatus::Archived,
        ]);
    }

    /**
     * A variant with reserved units. on_hand is raised only when the DB check
     * `reserved <= on_hand` needs it, so an existing stock level is kept.
     */
    public function withReserved(int $reserved): static
    {
        return $this->state(fn (array $attributes) => [
            'reserved' => $reserved,
            'on_hand' => max((int) ($attributes['on_hand'] ?? 0), $reserved),
        ]);
    }
}
