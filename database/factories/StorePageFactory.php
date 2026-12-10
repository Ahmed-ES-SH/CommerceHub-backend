<?php

namespace Database\Factories;

use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StorePage>
 */
#[UseModel(StorePage::class)]
class StorePageFactory extends Factory
{
    /**
     * Define the model's default state: an empty, unpublished page.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'draft_sections' => [],
            'published_sections' => [],
            'schema_version' => 1,
        ];
    }

    /**
     * A published page: the given sections are both the draft and the published copy.
     *
     * @param  array<int, array<string, mixed>>  $sections
     */
    public function published(array $sections): static
    {
        return $this->state(fn (array $attributes) => [
            'draft_sections' => $sections,
            'published_sections' => $sections,
            'published_at' => now(),
        ]);
    }
}
