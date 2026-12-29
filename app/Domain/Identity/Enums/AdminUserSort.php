<?php

namespace App\Domain\Identity\Enums;

/**
 * The orders the platform admin can ask the user list for (contracts/admin.md §User list).
 */
enum AdminUserSort: string
{
    case Name = 'name';
    case NameDesc = 'name-desc';
    case Joined = 'joined';
    case JoinedDesc = 'joined-desc';
}
