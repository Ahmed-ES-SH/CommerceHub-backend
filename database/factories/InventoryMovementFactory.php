<?php

namespace Database\Factories;

use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Enums\OrderActorType;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InventoryMovement>
 */
#[UseModel(InventoryMovement::class)]
class InventoryMovementFactory extends Factory
{
    /**
     * Define the model's default state: a vendor stock adjustment of +5 from zero.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'variant_id' => ProductVariant::factory(),
            'store_id' => fn (array $attributes) => ProductVariant::query()->whereKey($attributes['variant_id'])->value('store_id'),
            'order_id' => null,
            'type' => InventoryMovementType::Adjustment,
            'on_hand_delta' => 5,
            'reserved_delta' => 0,
            'on_hand_after' => 5,
            'reserved_after' => 0,
            'actor_type' => OrderActorType::Vendor,
            'note' => 'Initial stock',
        ];
    }
}
