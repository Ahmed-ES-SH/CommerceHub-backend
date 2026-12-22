<?php

namespace App\Domain\Payments\Exceptions;

use RuntimeException;

/**
 * Thrown by a payment event handler when the event no longer fits the order's state (for
 * example the order already expired). The event is recorded as `ignored` and never retried
 * (research R8, NFR-OPS-1).
 */
class PaymentEventNotApplicable extends RuntimeException
{
    /**
     * @param  bool  $isExpected  true for a normal repeat, which is logged as info instead of an error
     */
    public function __construct(string $message, public readonly bool $isExpected = false)
    {
        parent::__construct($message);
    }
}
