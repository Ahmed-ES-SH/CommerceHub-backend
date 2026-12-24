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
     * Which save wrote each change: the lowest id among the changes of that save. The changes of one
     * save share their actor and their cause, a reason or a payment event; a change without a cause is
     * a save of its own. Older saves gave each of their changes its own time, so the time can't tell.
     *
     * @param  iterable<self>  $history  one order's changes, lowest id first
     * @return array<int, int> keyed by change id
     */
    public static function saveIds(iterable $history): array
    {
        $saveIds = [];
        $firstIdOfCause = [];

        foreach ($history as $change) {
            if ($change->reason === null && $change->payment_event_id === null) {
                $saveIds[$change->id] = $change->id;

                continue;
            }

            $cause = implode('|', [
                $change->actor_type->value,
                $change->actor_id,
                $change->reason?->value,
                $change->payment_event_id,
            ]);
            $saveIds[$change->id] = $firstIdOfCause[$cause] ??= $change->id;
        }

        return $saveIds;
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
