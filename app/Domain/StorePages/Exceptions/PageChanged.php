<?php

namespace App\Domain\StorePages\Exceptions;

use App\Support\ApiException;
use App\Support\ErrorCode;

/**
 * The draft was saved from another tab or device after this one read it. Rendered as
 * `409 PAGE_CHANGED`.
 */
class PageChanged extends ApiException
{
    public function __construct()
    {
        parent::__construct(ErrorCode::PageChanged, 'This page was changed since you read it.');
    }
}
