<?php

namespace Database\Factories;

use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<NewsletterSubscriber>
 */
#[UseModel(NewsletterSubscriber::class)]
class NewsletterSubscriberFactory extends Factory
{
    /**
     * Define the model's default state: an active subscriber.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'store_id' => Store::factory(),
            'email' => fake()->unique()->safeEmail(),
            'subscribed_at' => now(),
        ];
    }
}
