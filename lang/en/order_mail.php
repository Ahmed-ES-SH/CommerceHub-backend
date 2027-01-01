<?php

/*
 * The order emails. The texts come from the frontend's build notes 23.
 */

return [
    'label_confirmation' => 'Order confirmation',
    'label_cancelled' => 'Order cancelled',
    'label_payment_refunded' => 'Payment refunded',
    'label_delayed' => 'Refund delayed',

    'see_order' => 'See order',
    'visit_store' => 'Visit store',
    'order_number' => 'Order number',
    'date' => 'Date',
    'payment' => 'Payment',
    'paid' => 'Paid',
    'ordered' => 'Ordered',
    'cancelled' => 'Cancelled',
    'expired' => 'Expired',

    'what_you_paid' => 'What you paid',
    'subtotal' => 'Subtotal',
    'discount' => 'Discount (:code)',
    'shipping' => 'Shipping',
    'free' => 'Free',
    'tax' => 'Tax (:rate%)',
    'total' => 'Total',
    'shipping_to' => 'Shipping to',
    'line' => ':quantity x :item: :total',
    'line_with_price' => ':quantity x :item, :price each: :total',

    'refunded_in_full' => 'Refunded in full',
    'refunded_in_full_line' => 'Refunded in full',
    'sent_back_on' => 'Sent back on :date',
    'why_cancelled' => 'Why it was cancelled',
    'why_sent_back' => 'Why we sent it back',
    'what_next' => 'What happens next',
    'bank' => "Your bank adds the money to your account, usually within 5 to 10 business days. Nothing will be shipped, and you don't need to do anything.",
    'refunded_row' => 'Refunded',
    'order_total' => 'Order total',
    'paid_and_refunded' => 'You paid, and we refunded',
    'still_owed' => 'Still owed to you',
    'want_it' => 'Want it after all?',
    'order_again' => 'You can place a new order at :store any time.',
    'order_again_link' => 'You can place a new order at :store any time:',
    'coupon_spent' => "Your coupon :code can't be used again.",
    'coupon_again' => 'You can use your coupon :code again.',

    'reason' => 'You get this email because you placed an order on CommerceHub.',
    'not_charged' => 'CommerceHub is a portfolio demo. Payments run in Stripe test mode, so no real money was charged.',
    'not_moved' => 'CommerceHub is a portfolio demo. Payments run in Stripe test mode, so no real money was moved.',
    'my_orders' => 'My orders',

    'confirmed' => [
        'subject' => 'Order :number is confirmed',
        'preview' => ':store has your order. You paid :amount.',
        'heading' => 'Your order is confirmed',
        'intro' => 'Thanks, :name. :store has your order and will pack it for shipping.',
        'demo_store' => 'This is the demo store. Its orders are deleted every night.',
        'steps' => [
            'pack' => ['title' => ':store packs your order', 'text' => 'It gets the items above ready to send.', 'line' => ':store packs your order.'],
            'ship' => ['title' => ':store ships it', 'text' => 'It goes to the address above.', 'line' => ':store ships it to the address above.'],
            'follow' => ['title' => 'You follow it online', 'text' => 'Your order page shows each step: processing, shipped, delivered.', 'line' => 'You follow it online. Your order page shows each step.'],
        ],
        'changed_mind' => 'Changed your mind?',
        'cancel' => 'You can cancel on your order page and get the full :amount back, until :store starts processing the order.',
    ],

    'refunded' => [
        'subject' => 'Order :number is cancelled and refunded',
        'subject_payment' => 'We refunded your payment for :number',
        'preview' => "We sent :amount back to your card. You don't need to do anything.",
        'intro' => 'Hi :name. We sent the full amount back to the card you paid with.',
        'CUSTOMER_CANCELLED' => [
            'heading' => 'Your order is cancelled and refunded',
            'reason' => 'You cancelled this order before :store started processing it.',
        ],
        'VENDOR_CANCELLED' => [
            'heading' => ':store cancelled your order',
            'reason' => ':store cancelled this order before processing it. You get the full amount back.',
        ],
        'ADMIN_CANCELLED' => [
            'heading' => 'We cancelled your order',
            'reason' => 'The CommerceHub team cancelled this order before it was processed. You get the full amount back.',
        ],
        'ORDER_NOT_PAYABLE' => [
            'heading' => 'Your payment arrived too late',
            'reason' => "Your order had already expired when the payment arrived, so we couldn't accept it.",
        ],
        'AMOUNT_MISMATCH' => [
            'heading' => "We couldn't accept your payment",
            'reason' => 'You paid :paid, but the order total was :total. We cancelled the order and sent your payment back.',
        ],
    ],

    'delayed' => [
        'subject' => 'Your refund for :number is delayed',
        'preview' => "The refund of :amount didn't go through. Our team has been alerted.",
        'heading' => 'Your refund is delayed',
        'text' => "Your order is cancelled, but the refund of :amount didn't go through. Our team has been alerted. You don't need to do anything. Your order page shows the latest status.",
        'text_expired' => "Your payment arrived after your order had expired, but the refund of :amount didn't go through. Our team has been alerted. You don't need to do anything. Your order page shows the latest status.",
    ],
];
