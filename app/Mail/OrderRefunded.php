<?php

namespace App\Mail;

use App\Domain\Coupons\Models\Coupon;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Mail\Support\MailPage;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Stripe confirmed the refund (email E2), in one of five versions by why the money went back.
 */
class OrderRefunded extends OrderRefundMail
{
    public function envelope(): Envelope
    {
        $key = $this->refusedThePayment($this->reason()) ? 'subject_payment' : 'subject';

        return new Envelope(subject: __("order_mail.refunded.{$key}", ['number' => $this->order->number]));
    }

    public function content(): Content
    {
        $page = MailPage::current();
        $reason = $this->reason();
        $isPaymentRefused = $this->refusedThePayment($reason);
        $refund = $this->refundData($page, $this->isNotTheOrderTotal() ? 'order_mail.paid_and_refunded' : 'order_mail.refunded_row');

        return new Content(view: 'mail.order.refunded', text: 'mail.order.refunded-text', with: [
            ...$refund,
            'label' => __($isPaymentRefused ? 'order_mail.label_payment_refunded' : 'order_mail.label_cancelled'),
            'headingKey' => "order_mail.refunded.{$reason->value}.heading",
            'reasonTitle' => __($isPaymentRefused ? 'order_mail.why_sent_back' : 'order_mail.why_cancelled'),
            'reasonKey' => "order_mail.refunded.{$reason->value}.reason",
            'reasonValues' => ['store' => $refund['storeName'], 'paid' => $refund['amount'], 'total' => $refund['orderTotal']],
            'sentOn' => $page->date($this->order->refunded_at),
            'couponLine' => $this->couponLine($reason),
            'canBuyAgain' => $this->order->store->canSell(),
        ]);
    }

    /**
     * Whether the order never took the money, instead of being cancelled after it was paid.
     */
    private function refusedThePayment(OrderStatusReason $reason): bool
    {
        return in_array($reason, [OrderStatusReason::OrderNotPayable, OrderStatusReason::AmountMismatch], true);
    }

    /**
     * A cancelled order keeps its coupon's use. A late payment's order expired and gave it back, unless
     * another order has taken it since or the coupon no longer works, and then nothing is said.
     *
     * @return array{string, string}|null the lang key and the code
     */
    private function couponLine(OrderStatusReason $reason): ?array
    {
        $code = $this->order->coupon_code;

        if ($code === null) {
            return null;
        }

        if ($reason !== OrderStatusReason::OrderNotPayable) {
            return ['order_mail.coupon_spent', $code];
        }

        return $this->canUseCouponAgain($this->order->coupon) ? ['order_mail.coupon_again', $code] : null;
    }

    private function canUseCouponAgain(?Coupon $coupon): bool
    {
        return $coupon !== null
            && $coupon->refusalAt(Coupon::clock()) === null
            && ! $coupon->hasReachedLimit($coupon->used_count)
            && $this->order->user->orders()
                ->where('coupon_id', $coupon->id)
                ->whereNot('status', OrderStatus::Expired)
                ->doesntExist();
    }
}
