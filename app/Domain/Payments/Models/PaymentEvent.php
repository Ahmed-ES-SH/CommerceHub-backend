<?php

namespace App\Domain\Payments\Models;

use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Enums\PaymentEventOutcome;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Models\Store;
use Database\Factories\PaymentEventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Stripe\Checkout\Session;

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
     * Whether nothing is left to do. A failed event is not finished: payments:reconcile runs it again.
     */
    public function isFinished(): bool
    {
        return in_array($this->outcome, [PaymentEventOutcome::Processed, PaymentEventOutcome::Ignored], true);
    }

    /**
     * The events that still have something to do, the ones isFinished() says no to.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function unfinished(Builder $query): void
    {
        $query->whereNull('outcome')->orWhere('outcome', PaymentEventOutcome::Failed);
    }

    /**
     * Whether a Checkout Session event says that the shopper's money arrived.
     */
    public function reportsPayment(): bool
    {
        return ($this->payload['data']['object']['payment_status'] ?? null) === Session::PAYMENT_STATUS_PAID;
    }

    /**
     * Whether the event is about an order that the demo reset may delete, so finding no order is expected.
     */
    public function isMarkedForDemoReset(): bool
    {
        return isset($this->payload['data']['object']['metadata'][StripeGateway::DemoResetMark]);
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
