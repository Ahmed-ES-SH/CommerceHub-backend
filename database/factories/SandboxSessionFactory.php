<?php

namespace Database\Factories;

use App\Domain\Demo\Models\SandboxSession;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SandboxSession>
 */
#[UseModel(SandboxSession::class)]
class SandboxSessionFactory extends Factory
{
    /**
     * Define the model's default state: a one-hour sandbox copy of a template store.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'store_id' => Store::factory()->state(['is_sandbox' => true]),
            'template_store_id' => Store::factory(),
            'expires_at' => now()->addHour(),
        ];
    }
}
