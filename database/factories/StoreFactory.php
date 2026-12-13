<?php

namespace Database\Factories;

use App\Domain\Identity\Models\User;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Support\StoreLimits;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Store>
 */
#[UseModel(Store::class)]
class StoreFactory extends Factory
{
    /**
     * Define the model's default state: a store waiting for review.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'owner_id' => User::factory(),
            'name' => rtrim(mb_substr($name, 0, StoreLimits::MAX_NAME_LENGTH)),
            'slug' => Str::slug(Str::limit($name, 60, '')).'-'.Str::lower(Str::random(6)),
            'description' => fake()->sentence(),
            'status' => StoreStatus::Pending,
            'submitted_at' => now(),
        ];
    }

    public function pending(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => StoreStatus::Pending,
            'reviewed_at' => null,
        ]);
    }

    public function active(): static
    {
        return $this->reviewedAs(StoreStatus::Active);
    }

    public function rejected(): static
    {
        return $this->reviewedAs(StoreStatus::Rejected)->state(fn (array $attributes) => [
            'rejection_reason' => 'The store description is incomplete.',
        ]);
    }

    public function suspended(): static
    {
        return $this->reviewedAs(StoreStatus::Suspended);
    }

    public function sellable(): static
    {
        return $this->active();
    }

    /**
     * A sandbox copy of the store: never listed to shoppers, whatever its status.
     */
    public function sandbox(): static
    {
        return $this->state(fn (array $attributes) => [
            'is_sandbox' => true,
        ]);
    }

    private function reviewedAs(StoreStatus $status): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => $status,
            'reviewed_at' => now(),
        ]);
    }
}
