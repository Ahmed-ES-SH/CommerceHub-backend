<?php

namespace App\Domain\Identity\Enums;

/**
 * What checking a typed confirmation code found. Expired also covers a code that was never sent or
 * ran out of tries.
 */
enum EmailCodeResult
{
    case Accepted;
    case Wrong;
    case Expired;
}
