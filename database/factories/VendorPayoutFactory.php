<?php

namespace Database\Factories;

use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<VendorPayout>
 */
#[UseModel(VendorPayout::class)]
class VendorPayoutFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'amount_cents' => 10000,
            'paid_by' => User::factory(),
            'paid_at' => now(),
        ];
    }
}
