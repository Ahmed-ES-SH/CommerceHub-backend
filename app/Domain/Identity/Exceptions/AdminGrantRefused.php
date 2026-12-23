<?php

namespace App\Domain\Identity\Exceptions;

use RuntimeException;

/**
 * The account may not become a platform admin; the message says why.
 */
class AdminGrantRefused extends RuntimeException {}
