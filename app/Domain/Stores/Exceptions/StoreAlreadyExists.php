<?php

namespace App\Domain\Stores\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;
use Throwable;

/**
 * A user has one store. Rendered as `422 STORE_ALREADY_EXISTS`.
 */
class StoreAlreadyExists extends ApiException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct(ErrorCode::StoreAlreadyExists, 'This user already owns a store.', previous: $previous);
    }
}
