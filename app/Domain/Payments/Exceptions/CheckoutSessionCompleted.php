<?php

namespace App\Domain\Payments\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;
use Throwable;

/**
 * The payment page could not be closed because the shopper has already paid on it. Payment wins:
 * the webhook confirms the order (spec §10.2). Rendered as `409 ORDER_ALREADY_PAID`.
 */
class CheckoutSessionCompleted extends ApiException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            ErrorCode::OrderAlreadyPaid,
            'Your previous order for this store has already been paid.',
            previous: $previous,
        );
    }
}
