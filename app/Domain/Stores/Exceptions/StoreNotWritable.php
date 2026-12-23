<?php

namespace App\Domain\Stores\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * A suspended store tried to change something. Rendered as `403 STORE_NOT_WRITABLE`.
 */
class StoreNotWritable extends ApiException
{
    public function __construct()
    {
        parent::__construct(ErrorCode::StoreNotWritable, 'This store is suspended and cannot make changes.');
    }
}
