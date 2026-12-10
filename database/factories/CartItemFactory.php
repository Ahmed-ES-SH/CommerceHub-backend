<?php

namespace Database\Factories;

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CartItem>
 */
#[UseModel(CartItem::class)]
class CartItemFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'variant_id' => ProductVariant::factory(),
            'store_id' => fn (array $attributes) => ProductVariant::query()->whereKey($attributes['variant_id'])->value('store_id'),
            'quantity' => 1,
        ];
    }
}
