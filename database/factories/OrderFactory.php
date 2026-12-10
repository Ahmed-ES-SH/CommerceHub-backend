<?php

namespace Database\Factories;

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
#[UseModel(Order::class)]
class OrderFactory extends Factory
{
    /**
     * Define the model's default state: a pending order whose totals satisfy every schema v6
     * check ($100 subtotal, $15 shipping, 14% tax, 5% platform fee).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'store_id' => Store::factory()->sellable(),
            'status' => OrderStatus::PendingPayment,
            'payment_status' => PaymentStatus::Unpaid,
            'subtotal_cents' => 10000,
            'discount_cents' => 0,
            'shipping_cents' => 1500,
            'tax_cents' => 1400,
            'grand_total_cents' => 12900,
            'platform_fee_cents' => 500,
            'tax_rate_bps' => 1400,
            'platform_fee_bps' => 500,
            'shipping_address' => [
                'recipient_name' => fake()->name(),
                'line1' => fake()->streetAddress(),
                'city' => fake()->city(),
                'postal_code' => fake()->postcode(),
                'country' => 'US',
            ],
            'reserved_until' => now()->addMinutes(30),
        ];
    }

    public function pendingPayment(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => OrderStatus::PendingPayment,
            'payment_status' => PaymentStatus::Unpaid,
        ]);
    }

    public function paid(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => OrderStatus::Confirmed,
            'payment_status' => PaymentStatus::Paid,
            'paid_at' => now(),
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => OrderStatus::Expired,
            'payment_status' => PaymentStatus::Unpaid,
            'expired_at' => now(),
        ]);
    }
}
