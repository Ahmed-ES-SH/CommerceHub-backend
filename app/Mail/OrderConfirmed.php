<?php

namespace App\Mail;

use App\Mail\Support\MailPage;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Locale;

/**
 * The payment arrived and the order is confirmed (email E1).
 */
class OrderConfirmed extends OrderMail
{
    public function envelope(): Envelope
    {
        return new Envelope(subject: __('order_mail.confirmed.subject', ['number' => $this->order->number]));
    }

    public function content(): Content
    {
        $page = MailPage::current();

        return new Content(view: 'mail.order.confirmed', text: 'mail.order.confirmed-text', with: [
            ...$this->orderData($page),
            'date' => $page->date($this->order->created_at),
            'subtotal' => $page->money($this->order->subtotal_cents, $this->order->currency),
            'adjustments' => $this->adjustmentRows($page),
            'total' => $page->money($this->order->grand_total_cents, $this->order->currency),
            'addressLines' => $this->addressLines($page),
            'isDemoStore' => $this->order->store->is_demo,
        ]);
    }

    /**
     * The address as it is written on a parcel, without the lines the customer left empty.
     *
     * @return list<string>
     */
    private function addressLines(MailPage $page): array
    {
        $address = $this->order->shipping_address;

        return array_values(array_filter([
            $address['recipient_name'],
            $address['line1'],
            $address['line2'] ?? null,
            trim($address['city'].' '.$address['postal_code']),
            $address['state'] ?? null,
            Locale::getDisplayRegion('und_'.$address['country'], $page->locale),
            $address['phone'] ?? null,
        ], filled(...)));
    }
}
