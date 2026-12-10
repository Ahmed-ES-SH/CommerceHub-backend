<?php

namespace App\Domain\Ledger\Enums;

/**
 * The immutable kinds of changes recorded in a vendor's ledger.
 */
enum LedgerEntryType: string
{
    case SaleCredit = 'sale_credit';
    case RefundDebit = 'refund_debit';
    case PayoutDebit = 'payout_debit';
}
