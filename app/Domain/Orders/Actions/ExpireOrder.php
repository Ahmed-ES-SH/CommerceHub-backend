<?php

namespace App\Domain\Orders\Actions;

use App\Domain\Inventory\Actions\ReleaseStock;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Support\ApiException;
use Illuminate\Support\Facades\DB;

/**
 * Ends an unpaid order: `expired` and its stock released, in one transaction (FR-030). Expiring
 * an order twice changes nothing; a paid order is refused. The caller closes the Stripe session
 * first.
 */
class ExpireOrder
{
    public function __construct(
        private TransitionOrder $transitionOrder,
        private ReleaseStock $releaseStock,
    ) {}

    /**
     * @param  OrderStatusReason|null  $reason  null when the payment page could not be opened: no
     *                                          reason in schema v6 describes that ending
     *
     * @throws ApiException ILLEGAL_TRANSITION
     */
    public function handle(
        Order $order,
        ?OrderStatusReason $reason,
        OrderActorType $actorType = OrderActorType::System,
        ?int $actorId = null,
    ): Order {
        DB::transaction(function () use ($order, $reason, $actorType, $actorId): void {
            $this->transitionOrder->handle($order, new OrderTransition(
                status: OrderStatus::Expired,
                actorType: $actorType,
                actorId: $actorId,
                reason: $reason,
            ));
            $this->releaseStock->handle($order, $actorType, $actorId);
        });

        return $order;
    }
}
