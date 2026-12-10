<?php

namespace App\Domain\Payments\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;
use Throwable;

/**
 * A Stripe call failed. Rendered as `502 PAYMENT_PROVIDER_UNAVAILABLE`; the Stripe message is
 * kept only as the previous exception, never shown to the client.
 */
class PaymentProviderUnavailable extends ApiException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(
            ErrorCode::PaymentProviderUnavailable,
            'The payment provider is unavailable. Please try again.',
            previous: $previous,
        );
    }
}
