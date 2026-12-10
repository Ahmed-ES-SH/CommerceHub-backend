<?php

namespace App\Domain\Orders\Data;

use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Payments\Models\PaymentEvent;

/**
 * A requested change to one or more of an order's status axes, with who made it and why
 * (`order_status_history`). A null axis is left as it is. `actorId` is dropped for `system`
 * and `stripe` actors.
 */
final readonly class OrderTransition
{
    /**
     * @param  array<string, mixed>|null  $metadata
     */
    public function __construct(
        public ?OrderStatus $status = null,
        public ?PaymentStatus $paymentStatus = null,
        public ?FulfillmentStatus $fulfillmentStatus = null,
        public OrderActorType $actorType = OrderActorType::System,
        public ?int $actorId = null,
        public ?OrderStatusReason $reason = null,
        public ?PaymentEvent $paymentEvent = null,
        public ?array $metadata = null,
    ) {}
}
