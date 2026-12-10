<?php

namespace App\Domain\Payments\Models;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Stores\Models\Store;
use Database\Factories\PaymentEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A verified Stripe webhook event, stored once per `stripe_event_id` (data-model.md
 * §PaymentEvent). `received_at` is set by the database.
 */
#[WithoutTimestamps]
#[UseFactory(PaymentEventFactory::class)]
#[Fillable([
    'stripe_event_id', 'type', 'api_version', 'livemode', 'object_type', 'object_id', 'order_id', 'store_id', 'payload',
    'stripe_created_at', 'processed_at', 'outcome', 'attempts', 'error',
])]
class PaymentEvent extends Model
{
    /** @use HasFactory<PaymentEventFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'livemode' => 'boolean',
            'payload' => 'array',
            'stripe_created_at' => 'datetime',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
            'outcome' => PaymentEventOutcome::class,
            'attempts' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Store, $this>
     */
    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }
}
