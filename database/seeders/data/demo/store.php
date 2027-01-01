<?php

/*
 * The demo store: its settings, landing page, newsletter subscribers and payout. Ages count back
 * from the moment of the restore. The page names its picked products by slug.
 */
return [
    'name' => 'Demo Store',
    'slug' => 'demo-store',
    'description' => 'Handmade homeware, knitwear and stationery from a sample store, for trying out CommerceHub.',
    'theme' => ['primary_color' => '#0f766e', 'font' => 'young-serif'],
    'opened_days_ago' => 45,
    'page' => [
        [
            'type' => 'hero',
            'props' => [
                'heading' => 'Made by hand, used every day',
                'subheading' => 'Stoneware, wool and paper in small batches. This is a demo store: look around, order with a test card and see how a store works.',
            ],
        ],
        [
            'type' => 'featured_products',
            'props' => [
                'heading' => 'Start here',
                'product_slugs' => ['hand-pinched-stoneware-mug', 'hand-knit-wool-beanie', 'red-clay-teapot', 'zebra-haworthia'],
            ],
        ],
        [
            'type' => 'text_image',
            'props' => [
                'heading' => 'Small batches',
                'body' => 'Every piece of pottery is shaped and fired a few at a time, so no two are quite alike. Hats are knitted to order in the colder months.',
            ],
        ],
        [
            'type' => 'product_grid',
            'props' => [
                'heading' => 'Everything in the shop',
                'show_filter' => true,
            ],
        ],
        [
            'type' => 'newsletter_cta',
            'props' => [
                'heading' => 'Stay in the loop',
                'body' => 'News and offers from Demo Store, now and then.',
                'button_label' => 'Subscribe',
            ],
        ],
    ],
    // The part before `@example.com` => how many hours ago that person signed up.
    'subscribers' => [
        'mona.hassan' => 5,
        'omar.khaled' => 27,
        'sara.nabil' => 52,
        'youssef.adel' => 98,
        'nour.ibrahim' => 170,
        'karim.mostafa' => 266,
        'laila.samir' => 390,
        'hany.farouk' => 525,
        'dina.fathy' => 700,
        'tarek.zaki' => 905,
        'salma.gamal' => 1180,
        'rami.lotfy' => 1500,
    ],
    // Pays out everything that was available on that day.
    'payout' => ['days_ago' => 14, 'reference' => 'DEMO-0001', 'note' => 'Sample payout. No money moved.'],
];
