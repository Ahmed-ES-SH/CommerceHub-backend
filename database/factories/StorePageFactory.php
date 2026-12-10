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
}
