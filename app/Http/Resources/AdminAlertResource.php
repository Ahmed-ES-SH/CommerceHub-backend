<?php

namespace App\Http\Resources;

use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Demo\Support\PersonalDataMask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An alert as the admin's order shows it and as resolving answers (contracts/admin.md `Alert`). Its
 * message is left out, because it can hold a Stripe id. Load `order`, `store` and `resolver`.
 *
 * @mixin AdminAlert
 */
class AdminAlertResource extends JsonResource
{
    /**
     * @return array{id: int, type: string, order: array{number: string}|null, store: array{id: int, name: string}|null, created_at: string, resolved_at: ?string, resolved_by: ?string, resolution_note: ?string}
     */
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'type' => $this->type->value,
            'order' => $this->order === null ? null : ['number' => $this->order->number],
            'store' => $this->store === null ? null : ['id' => $this->store->id, 'name' => $this->store->name],
            'created_at' => $this->created_at->toIso8601String(),
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'resolved_by' => $this->resolver === null ? null : PersonalDataMask::name($viewer, $this->resolver),
            // Free text that may name anyone, so a viewer who sees hidden names gets none of it.
            'resolution_note' => PersonalDataMask::hidesRealPeople($viewer) ? null : $this->resolution_note,
        ];
    }
}
