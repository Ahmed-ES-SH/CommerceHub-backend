<?php

namespace App\Domain\Alerts\Enums;

/**
 * Which alerts the platform admin asks the alert list for (contracts/admin.md §Alert list).
 */
enum AdminAlertState: string
{
    case Open = 'open';
    case Resolved = 'resolved';
}
