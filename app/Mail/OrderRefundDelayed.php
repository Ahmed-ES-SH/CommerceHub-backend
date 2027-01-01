<?php

namespace App\Mail;

use App\Domain\Orders\Enums\OrderStatusReason;
use App\Mail\Support\MailPage;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Stripe reported that the refund failed (email E3, PRD OQ-33), so the customer still hears that the
 * order ended.
 */
class OrderRefundDelayed extends OrderRefundMail
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('order_mail.delayed.subject', ['number' => $this->order->number]));
    }

    public function content(): Content
    {
        $page = MailPage::current();
        // A late payment's order was never cancelled: it had expired.
        $isLatePayment = $this->reason() === OrderStatusReason::OrderNotPayable;

        return new Content(view: 'mail.order.refund-delayed', text: 'mail.order.refund-delayed-text', with: [
            ...$this->refundData($page, 'order_mail.still_owed'),
            'label' => __($isLatePayment ? 'order_mail.label_delayed' : 'order_mail.label_cancelled'),
            'textKey' => $isLatePayment ? 'order_mail.delayed.text_expired' : 'order_mail.delayed.text',
        ]);
    }
}
