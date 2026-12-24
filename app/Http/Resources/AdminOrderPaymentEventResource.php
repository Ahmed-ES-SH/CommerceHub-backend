<?php

namespace App\Http\Resources;

use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Models\PaymentEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What the admin reads of a stored Stripe event (contracts/admin.md `AdminOrderHistoryEntry`): its
 * type, its amount and when Stripe made it. Never an id or the payload.
 *
 * @mixin PaymentEvent
 */
class AdminOrderPaymentEventResource extends JsonResource
{
    /**
     * @return array{type: string, amount_cents: ?int, occurred_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'type' => $this->type,
            'amount_cents' => self::amountCents($this->resource),
            'occurred_at' => $this->stripe_created_at->toIso8601String(),
        ];
    }

    /**
     * What the shopper paid, read from the event that recorded the payment, so it can differ from the
     * order's total. Null when nothing was ever paid. Load `statusChanges.paymentEvent`.
     */
    public static function paidAmountCents(Order $order): ?int
    {
        $payment = $order->statusChanges->first(fn (OrderStatusChange $change) => $change->axis === OrderStatusAxis::PaymentStatus
            && $change->to_value === PaymentStatus::Paid->value);
        $event = $payment?->paymentEvent;

        return $event === null ? null : self::amountCents($event);
    }

    /**
     * A Checkout Session names its amount `amount_total`, a refund `amount`. Not every event has one.
     */
    private static function amountCents(PaymentEvent $event): ?int
    {
        $stripeObject = $event->payload['data']['object'];

        return $stripeObject['amount_total'] ?? $stripeObject['amount'] ?? null;
    }
}
