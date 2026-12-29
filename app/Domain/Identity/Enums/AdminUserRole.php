<?php

namespace App\Domain\Identity\Enums;

/**
 * The roles the platform admin can filter the user list by (contracts/admin.md §User list). A shopper
 * has no store and isn't an admin; an admin can own a store.
 */
enum AdminUserRole: string
{
    case Shopper = 'shopper';
    case Owner = 'owner';
    case Admin = 'admin';
}
