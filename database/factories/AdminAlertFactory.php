<?php

namespace Database\Factories;

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use Illuminate\Database\Eloquent\Factories\Attributes\UseModel;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AdminAlert>
 */
#[UseModel(AdminAlert::class)]
class AdminAlertFactory extends Factory
{
    /**
     * Define the model's default state: an open alert that needs no order.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'type' => AdminAlertType::WebhookProcessingFailed,
            'message' => 'A webhook event could not be processed.',
        ];
    }
}
