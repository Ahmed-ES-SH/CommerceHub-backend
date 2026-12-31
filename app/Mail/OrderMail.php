<?php

namespace App\Mail;

use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Mail\Support\MailPage;
use Illuminate\Support\HtmlString;

/**
 * What every email about an order shows. Names and prices are the order's own, not the product's,
 * because products change later.
 */
abstract class OrderMail extends TransactionalMail
{
    public function __construct(public Order $order)
    {
        parent::__construct();
    }

    protected function recipient(): User
    {
        return $this->order->user;
    }

    /**
     * @return array<string, mixed>
     */
    protected function orderData(MailPage $page): array
    {
        return [
            ...$this->storeData($this->order->store, $page),
            'page' => $page,
            'number' => $this->order->number,
            'greetingName' => $page->greetingName($this->order->user->name),
            'orderUrl' => $page->url("/orders/{$this->order->number}"),
            'ordersUrl' => $page->url('/orders'),
            'lines' => $this->order->items()->orderBy('id')->get()->map(fn (OrderItem $item): array => [
                'name' => $item->product_name,
                'variant' => $item->variant_label,
                // Name and option together, as the plain-text part writes them.
                'item' => implode(', ', array_filter([$item->product_name, $item->variant_label], filled(...))),
                'quantity' => $item->quantity,
                'price' => $page->money($item->unit_price_cents, $this->order->currency),
                'total' => $page->money($item->line_total_cents, $this->order->currency),
            ])->all(),
        ];
    }

    /**
     * The receipt rows between the subtotal and the total: discount, shipping and tax.
     *
     * @return list<array{0: string, 1: string, 2?: HtmlString}> label, value and, for a label that names a code, its HTML
     */
    protected function adjustmentRows(MailPage $page): array
    {
        $money = fn (int $cents): string => $page->money($cents, $this->order->currency);
        $rows = [];

        if ($this->order->discount_cents > 0) {
            $code = (string) $this->order->coupon_code;
            $rows[] = [__('order_mail.discount', ['code' => $code]), '−'.$money($this->order->discount_cents), $page->line('order_mail.discount', ['code' => $code])];
        }

        $rows[] = [__('order_mail.shipping'), $this->order->shipping_cents === 0 ? __('order_mail.free') : $money($this->order->shipping_cents)];
        $rows[] = [__('order_mail.tax', ['rate' => $this->order->tax_rate_bps / 100]), $money($this->order->tax_cents)];

        return $rows;
    }
}
