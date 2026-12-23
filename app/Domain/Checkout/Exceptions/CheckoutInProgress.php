<?php

namespace App\Domain\Checkout\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * Another request of the same shopper is still opening the payment page for this store. Rendered
 * as `429 TOO_MANY_REQUESTS`: trying again returns that request's order.
 */
class CheckoutInProgress extends ApiException
{
    private const int RetryAfterSeconds = 5;

    public function __construct(Throwable $previous)
    {
        parent::__construct(
            ErrorCode::TooManyRequests,
            'Your checkout is already being prepared. Please try again in a moment.',
            previous: $previous,
        );
    }

    public function render(): JsonResponse
    {
        return parent::render()->header('Retry-After', self::RetryAfterSeconds);
    }
}
