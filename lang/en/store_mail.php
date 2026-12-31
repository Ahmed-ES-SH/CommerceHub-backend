<?php

/*
 * The store emails. The texts come from the frontend's build notes 24.
 */

return [
    'my_dashboard' => 'Your dashboard',
    'view_store' => 'View store',
    'not_moved' => 'CommerceHub is a portfolio demo. Payments run in Stripe test mode, so no real money moves.',

    'approved' => [
        'label' => 'Store approved',
        'subject' => ':store is open on CommerceHub',
        'preview_first_three' => 'Your store was approved. Here are your first three steps.',
        'preview_first_two' => 'Your store was approved. Here are your first two steps.',
        'heading' => 'Your store is open',
        'intro' => 'Good news, :name. We approved :store. Shoppers can visit it and buy from it now.',
        'open_dashboard' => 'Open dashboard',
        'window_empty' => 'Your window is ready for its first product.',
        'first_three' => 'Your first three steps',
        'first_two' => 'Your first two steps',
        'check_products' => [
            'title' => 'Check your products',
            'text' => 'Each one needs photos, a price and the number you have in stock.',
            'link' => 'Go to products',
        ],
        'add_product' => [
            'title' => 'Add your first product',
            'text' => 'Include photos, a price and how many you have.',
            'link' => 'Add product',
        ],
        'add_logo' => [
            'title' => 'Add your logo',
            'text' => "Without one, shoppers see your store's initials.",
            'link' => 'Go to store settings',
        ],
        'build_page' => [
            'title' => 'Build your landing page',
            'text' => 'Choose the sections shoppers see first.',
            'link' => 'Go to landing page',
        ],
        'paid_title' => 'How you get paid',
        'days' => '{1} :count day|[2,*] :count days',
        'fee' => 'Our fee on each sale, before tax and shipping.',
        'hold' => 'Your share of each sale stays on hold. Then it is ready to be paid out.',
        'no_setup_title' => 'No payment setup',
        'no_setup' => 'CommerceHub collects the payments and records every payout on your Balance page. We never ask for your bank details.',
        'reason' => 'You get this email because you opened a store on CommerceHub.',
    ],

    'rejected' => [
        'label' => 'Store review',
        'subject' => ':store needs a change before it can open',
        'preview' => 'See the reason from our team, fix it and send your store again.',
        'heading' => "Your store isn't approved yet",
        'intro' => 'Hi :name. Thank you for sending us :store. Something needs to change before it can open. You can fix it and send it again.',
        'reason_title' => 'Reason from our team',
        'reviewed_on' => 'Reviewed on :date',
        'resend' => 'Fix and resend',
        'sent_title' => 'What you sent us',
        'store_name' => 'Store name',
        'web_address' => 'Web address',
        'description' => 'Description',
        'not_filled' => 'Not filled in',
        'steps_title' => 'How to open your store',
        'steps' => [
            'change' => ['title' => 'Change what our team asked for', 'text' => 'Everything you filled in is saved.'],
            'send' => ['title' => 'Send your store again', 'text' => 'It goes back to our team for review.'],
            'answer' => ['title' => 'We email you the answer', 'text' => 'Once it is approved, shoppers can visit and buy.'],
        ],
        'shelves_title' => 'Get your shelves ready',
        'shelves' => 'You can already add products, photos and your logo. They are ready when your store opens.',
        'reason' => 'You get this email because you sent a store for review on CommerceHub.',
    ],
];
