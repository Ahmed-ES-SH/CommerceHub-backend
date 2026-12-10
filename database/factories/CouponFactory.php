<?php

namespace Database\Factories;

use App\Domain\Coupons\Enums\CouponType;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Coupon>
 */
#[UseModel(Coupon::class)]
class CouponFactory extends Factory
{
    /**
     * Define the model's default state: an active, unlimited $10 off coupon.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'code' => 'SAVE-'.Str::upper(Str::random(8)),
            'type' => CouponType::Fixed,
            'amount_cents' => 1000,
            'percent_bps' => null,
            'is_active' => true,
        ];
    }

    public function fixed(int $amountCents = 1000): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => CouponType::Fixed,
            'amount_cents' => $amountCents,
            'percent_bps' => null,
        ]);
    }

    public function percentage(int $percentBps = 1000): static
    {
        return $this->state(fn (array $attributes) => [
            'type' => CouponType::Percentage,
            'amount_cents' => null,
            'percent_bps' => $percentBps,
        ]);
    }
}
