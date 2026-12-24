<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Orders\Models\OrderStatusChange;
use Illuminate\Http\Request;

/**
 * A history entry with who made it and the Stripe event behind it (contracts/admin.md
 * `AdminOrderHistoryEntry`). Load `actor` and `paymentEvent`.
 *
 * @mixin OrderStatusChange
 */
class AdminOrderStatusChangeResource extends OrderStatusChangeResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            // No account for a system or Stripe change, or once the account is deleted.
            'actor_name' => $this->actor === null ? null : PersonalDataMask::name($request->user(), $this->actor),
            'payment_event' => $this->paymentEvent === null ? null : new AdminOrderPaymentEventResource($this->paymentEvent),
        ];
    }
}
