<?php

namespace Database\Factories;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderItem>
 */
#[UseModel(OrderItem::class)]
class OrderItemFactory extends Factory
{
    /**
     * Define the model's default state: one unit of a variant from the order's own store.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'store_id' => fn (array $attributes) => Order::query()->whereKey($attributes['order_id'])->value('store_id'),
            'variant_id' => fn (array $attributes) => ProductVariant::factory()
                ->for(Product::factory()->state(['store_id' => $attributes['store_id']])),
            'product_name' => fake()->words(3, true),
            'variant_label' => '',
            'sku' => fn (array $attributes) => ProductVariant::query()->whereKey($attributes['variant_id'])->value('sku'),
            'unit_price_cents' => 2500,
            'quantity' => 1,
            'line_total_cents' => fn (array $attributes) => $attributes['unit_price_cents'] * $attributes['quantity'],
        ];
    }
}
