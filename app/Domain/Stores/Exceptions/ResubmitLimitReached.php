<?php

namespace App\Domain\Stores\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;

/**
 * A rejected store has used up its resends. Rendered as `429 RESUBMIT_LIMIT_REACHED` with the whole
 * seconds left in `Retry-After`, because the wait can be a day.
 */
class ResubmitLimitReached extends ApiException
{
    public function __construct(private readonly CarbonInterface $availableAt)
    {
        parent::__construct(ErrorCode::ResubmitLimitReached, 'The store resubmission limit has been reached.');
    }

    public function render(): JsonResponse
    {
        $secondsLeft = max(1, (int) ceil(now()->diffInSeconds($this->availableAt)));

        return parent::render()->header('Retry-After', (string) $secondsLeft);
    }
}
