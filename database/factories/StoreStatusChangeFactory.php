<?php

namespace Database\Factories;

use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StoreStatusChange>
 */
#[UseModel(StoreStatusChange::class)]
class StoreStatusChangeFactory extends Factory
{
    /**
     * Define the model's default state: the store's creation.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'from_status' => null,
            'to_status' => StoreStatus::Pending,
            'actor_type' => 'system',
        ];
    }
}
