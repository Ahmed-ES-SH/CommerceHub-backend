<?php

namespace Database\Factories;

use App\Domain\Cart\Models\CartMerge;
use App\Domain\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CartMerge>
 */
#[UseModel(CartMerge::class)]
class CartMergeFactory extends Factory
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
            'merge_id' => fake()->uuid(),
        ];
    }
}
