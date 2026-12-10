<?php

namespace App\Domain\Orders\Models;

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Payments\Models\PaymentEvent;
use Database\Factories\OrderStatusChangeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One axis change of an order (`order_status_history`), written by TransitionOrder in the same
 * transaction as the change.
 */
#[Table('order_status_history')]
#[UseFactory(OrderStatusChangeFactory::class)]
#[Fillable([
    'order_id', 'axis', 'from_value', 'to_value', 'actor_type', 'actor_id', 'reason',
    'payment_event_id', 'metadata',
])]
class OrderStatusChange extends Model
{
    /** @use HasFactory<OrderStatusChangeFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'axis' => OrderStatusAxis::class,
            'actor_type' => OrderActorType::class,
            'reason' => OrderStatusReason::class,
            'metadata' => 'array',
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
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /**
     * @return BelongsTo<PaymentEvent, $this>
     */
    public function paymentEvent(): BelongsTo
    {
        return $this->belongsTo(PaymentEvent::class);
    }
}
