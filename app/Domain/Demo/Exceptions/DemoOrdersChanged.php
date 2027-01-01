<?php

namespace App\Domain\Demo\Exceptions;

use RuntimeException;

/**
 * An order appeared, or came to need Stripe, while the demo was being reset.
 */
class DemoOrdersChanged extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Orders of the demo kept changing while it was being reset.');
    }
}
