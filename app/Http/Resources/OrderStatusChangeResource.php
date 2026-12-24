<?php

namespace App\Http\Resources;

use App\Domain\Orders\Models\OrderStatusChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Collection;

/**
 * One step of an order's history. It names the kind of actor, never the person. Built through
 * history(), because `save_id` depends on the other entries.
 *
 * @mixin OrderStatusChange
 */
class OrderStatusChangeResource extends JsonResource
{
    private int $saveId;

    /**
     * The entries of an order's whole history.
     *
     * @param  Collection<int, OrderStatusChange>  $history  lowest id first
     */
    public static function history(Collection $history): AnonymousResourceCollection
    {
        $saveIds = OrderStatusChange::saveIds($history);
        $entries = static::collection($history);
        $entries->collection->each(fn (self $entry) => $entry->saveId = $saveIds[$entry->id]);

        return $entries;
    }

    /**
     * @return array{id: int, save_id: int, axis: string, from: ?string, to: string, actor_type: string, reason: ?string, at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            /** @var int */
            'save_id' => $this->saveId,
            'axis' => $this->axis->value,
            'from' => $this->from_value,
            'to' => $this->to_value,
            'actor_type' => $this->actor_type->value,
            'reason' => $this->reason?->value,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
