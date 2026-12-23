<?php

namespace App\Domain\Payments\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;
use Throwable;

/**
 * An order could not be ended because the shopper has already paid on its payment page. Payment wins:
 * the webhook confirms the order, or already has (spec §10.2). Rendered as
 * `409 ORDER_ALREADY_PAID` with the paid order's number.
 */
class CheckoutSessionCompleted extends ApiException
{
    public function __construct(string $orderNumber, ?Throwable $previous = null)
    {
        parent::__construct(
            ErrorCode::OrderAlreadyPaid,
            "Order {$orderNumber} has already been paid.",
            details: ['order_number' => $orderNumber],
            previous: $previous,
        );
    }
}
