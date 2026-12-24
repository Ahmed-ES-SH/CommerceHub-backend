<?php

namespace App\Domain\Orders\Actions;

use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * The seller moves a confirmed order's delivery one step forward (US-ORD-01 AC2). TransitionOrder
 * decides from the locked order: asking again for the step it is at changes nothing, so a request can be
 * repeated, and a skipped or backward step, or an order that is not confirmed, is refused.
 */
class AdvanceFulfillment
{
    public function __construct(private TransitionOrder $transitionOrder) {}

    /**
     * @param  FulfillmentStatus  $to  `processing`, `shipped` or `delivered`
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    public function handle(Order $order, FulfillmentStatus $to, int $vendorId): Order
    {
        // Where a delivery starts is not a step: without this, asking for it would pass as a repeat.
        if ($to === FulfillmentStatus::Unfulfilled) {
            throw new ApiException(ErrorCode::IllegalTransition, "Order {$order->number}: no delivery step leads to {$to->value}.");
        }

        return $this->transitionOrder->handle($order, new OrderTransition(
            fulfillmentStatus: $to,
            actorType: OrderActorType::Vendor,
            actorId: $vendorId,
        ));
    }
}
