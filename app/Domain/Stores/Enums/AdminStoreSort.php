<?php

namespace App\Domain\Stores\Enums;

/**
 * The orders the platform admin can ask the store list for (contracts/admin.md §Store list).
 */
enum AdminStoreSort: string
{
    case Name = 'name';
    case NameDesc = 'name-desc';
    case Change = 'change';
    case ChangeDesc = 'change-desc';
}
