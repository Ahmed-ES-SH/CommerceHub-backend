<?php

namespace App\Mail;

use App\Domain\Orders\Enums\OrderStatusAxis;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Mail\Support\MailPage;

/**
 * An email about an order's refund. The amount and currency are the refund's own, never the order's
 * total: after a wrong payment they differ.
 */
abstract class OrderRefundMail extends OrderMail
{
    public function __construct(Order $order, public int $amountMinorUnits, public string $currency)
    {
        parent::__construct($order);
    }

    /**
     * Why the money is going back, as the order's history recorded it when the refund started.
     */
    protected function reason(): OrderStatusReason
    {
        return $this->order->statusChanges()
            ->where('axis', OrderStatusAxis::PaymentStatus)
            ->where('to_value', PaymentStatus::RefundPending)
            ->sole()
            ->reason;
    }

    protected function isNotTheOrderTotal(): bool
    {
        return $this->amountMinorUnits !== $this->order->grand_total_cents
            || strcasecmp($this->currency, $this->order->currency) !== 0;
    }

    /**
     * @param  string  $totalLabel  the lang key of the receipt's last line, which carries the refunded amount
     * @return array<string, mixed>
     */
    protected function refundData(MailPage $page, string $totalLabel): array
    {
        $isLatePayment = $this->reason() === OrderStatusReason::OrderNotPayable;
        $amount = $page->money($this->amountMinorUnits, $this->currency);
        $orderTotal = $page->money($this->order->grand_total_cents, $this->order->currency);
        $rows = $this->adjustmentRows($page);

        // Also a late payment can be of another amount, and then the lines above don't add up to it.
        if ($this->isNotTheOrderTotal()) {
            $rows[] = [__('order_mail.order_total'), $orderTotal];
        }

        return [
            ...$this->orderData($page),
            'amount' => $amount,
            'orderTotal' => $orderTotal,
            'adjustments' => $rows,
            'totalLabel' => __($totalLabel),
            'orderedOn' => $page->date($this->order->created_at),
            // A late payment's order expired; every other refunded order was cancelled.
            'endedLabel' => __($isLatePayment ? 'order_mail.expired' : 'order_mail.cancelled'),
            'endedOn' => $page->date($isLatePayment ? $this->order->expired_at : $this->order->cancelled_at),
        ];
    }
}
