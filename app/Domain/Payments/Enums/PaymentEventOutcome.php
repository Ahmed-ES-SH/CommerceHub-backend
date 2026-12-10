<?php

namespace App\Domain\Payments\Enums;

/**
 * Result of processing a stored webhook event (`data-model.md` `PaymentEvent.outcome`).
 */
enum PaymentEventOutcome: string
{
    case Processed = 'processed';
    case Ignored = 'ignored';
    case Failed = 'failed';
}
