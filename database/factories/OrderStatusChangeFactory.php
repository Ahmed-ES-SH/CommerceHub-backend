<?php

namespace Database\Factories;

use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OrderStatusChange>
 */
#[UseModel(OrderStatusChange::class)]
class OrderStatusChangeFactory extends Factory
{
    /**
     * Define the model's default state: the order's creation.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'order_id' => Order::factory(),
            'axis' => OrderStatusAxis::Status,
            'from_value' => null,
            'to_value' => OrderStatus::PendingPayment->value,
            'actor_type' => OrderActorType::System,
            'actor_id' => null,
        ];
    }
}
