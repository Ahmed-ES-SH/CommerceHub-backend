<?php

namespace App\Domain\Identity\Enums;

/**
 * The role a demo account showcases (`data-model.md` `User.demo_role`); one account per role.
 */
enum DemoRole: string
{
    case Customer = 'customer';
    case Vendor = 'vendor';
    case Admin = 'admin';
}
