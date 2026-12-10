<?php

namespace App\Domain\Alerts\Enums;

/**
 * What an admin alert is about (`data-model.md` `AdminAlert.type`). Only `webhook_processing_failed` may have no order.
 */
enum AdminAlertType: string
{
    case RefundFailed = 'refund_failed';
    case AutoRefundAmountMismatch = 'auto_refund_amount_mismatch';
    case AutoRefundOrderNotPayable = 'auto_refund_order_not_payable';
    case WebhookProcessingFailed = 'webhook_processing_failed';
}
