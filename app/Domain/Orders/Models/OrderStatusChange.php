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
     * save share their actor and their cause, a reason or a payment event. Older saves gave each of
     * their changes its own time, so there the time can't tell. Without a cause, changes are one save
     * when they share the actor and the exact time, and only across axes: one save moves an axis once,
     * so two steps of one axis are never joined.
     *
     * @param  iterable<self>  $history  one order's changes, lowest id first
     * @return array<int, int> keyed by change id
     */
    public static function saveIds(iterable $history): array
    {
        $saveIds = [];
        $firstIds = [];
        $stepsSoFar = [];

        foreach ($history as $change) {
            $save = $change->saveSignature();

            if ($change->reason === null && $change->payment_event_id === null) {
                // The nth change of an axis at one moment belongs with the nth change of every other axis.
                $moment = "{$save}|{$change->created_at->format('U.u')}";
                $axisAtMoment = "{$moment}|{$change->axis->value}";
                $stepsSoFar[$axisAtMoment] = ($stepsSoFar[$axisAtMoment] ?? 0) + 1;
                $save = "{$moment}|{$stepsSoFar[$axisAtMoment]}";
            }

            $saveIds[$change->id] = $firstIds[$save] ??= $change->id;
        }

        return $saveIds;
    }

    /**
     * Who made the change and why.
     */
    private function saveSignature(): string
    {
        return implode('|', [
            $this->actor_type->value,
            $this->actor_id,
            $this->reason?->value,
            $this->payment_event_id,
        ]);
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
