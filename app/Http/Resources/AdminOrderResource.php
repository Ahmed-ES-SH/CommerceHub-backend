<?php

namespace App\Http\Resources;

use App\Domain\Demo\Support\PersonalDataMask;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * One order as the platform admin reads it (contracts/admin.md `AdminOrder`), also the answer to
 * cancelling it. Load the order with LoadAdminOrder.
 *
 * @mixin Order
 */
class AdminOrderResource extends OrderResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->orderFields(),
            ...$this->fullOrderFields($request),
            'store' => $this->storeDetails($request),
            'customer' => $this->customer($request->user()),
            'expired_at' => $this->expired_at?->toIso8601String(),
            'cancelled_at' => $this->cancelled_at?->toIso8601String(),
            ...(new OrderShareResource($this->resource))->toArray($request),
            'paid_amount_cents' => AdminOrderPaymentEventResource::paidAmountCents($this->resource),
            'refund_failure_reason' => $this->refund_failure_reason,
            'alerts' => AdminAlertResource::collection($this->alerts),
        ];
    }

    protected function history(): AnonymousResourceCollection
    {
        return AdminOrderStatusChangeResource::history($this->statusChanges);
    }

    /**
     * The store as the list sends it, with its status and its owner.
     *
     * @return array<string, mixed>
     */
    private function storeDetails(Request $request): array
    {
        return [
            ...AdminOrderStoreResource::make($this->store)->resolve($request),
            'status' => $this->store->status->value,
            'owner_name' => PersonalDataMask::name($request->user(), $this->store->owner),
        ];
    }

    /**
     * @return array{id: int, name: string, email: string, is_hidden: bool}
     */
    private function customer(User $viewer): array
    {
        return [
            'id' => $this->user->id,
            'name' => PersonalDataMask::name($viewer, $this->user),
            'email' => PersonalDataMask::email($viewer, $this->user),
            'is_hidden' => PersonalDataMask::hides($viewer, $this->user),
        ];
    }
}
