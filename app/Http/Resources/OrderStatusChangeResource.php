<?php

namespace App\Http\Resources;

use App\Domain\Orders\Models\OrderStatusChange;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One step of an order's history. It names the kind of actor, never the person.
 *
 * @mixin OrderStatusChange
 */
class OrderStatusChangeResource extends JsonResource
{
    /**
     * @return array{axis: string, from: ?string, to: string, actor_type: string, reason: ?string, at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'axis' => $this->axis->value,
            'from' => $this->from_value,
            'to' => $this->to_value,
            'actor_type' => $this->actor_type->value,
            'reason' => $this->reason?->value,
            'at' => $this->created_at->toIso8601String(),
        ];
    }
}
