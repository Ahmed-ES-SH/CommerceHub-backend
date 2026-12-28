<?php

namespace App\Domain\Checkout\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;
use Illuminate\Http\JsonResponse;
use Throwable;

/**
 * No payment page can be given out right now, and trying again shortly works. Either another request
 * of the same shopper is still opening this store's page, and trying again returns that request's
 * order, or the order ended while its page was being opened, or the coupon changed while the order
 * was being made, and trying again makes a new one. Rendered as `429 TOO_MANY_REQUESTS`.
 */
class CheckoutInProgress extends ApiException
{
    private const int RetryAfterSeconds = 5;

    public function __construct(?Throwable $previous = null)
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
