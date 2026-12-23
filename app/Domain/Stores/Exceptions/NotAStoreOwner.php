<?php

namespace App\Domain\Stores\Exceptions;

use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The user has no store. Rendered as the plain `403 FORBIDDEN` of every vendor route and, being an
 * HTTP exception, not logged.
 */
class NotAStoreOwner extends AccessDeniedHttpException
{
    public function __construct()
    {
        parent::__construct('Only store owners can do this.');
    }
}
