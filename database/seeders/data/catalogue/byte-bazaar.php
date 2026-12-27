<?php

return [
    'slug' => 'byte-bazaar',
    'name' => 'Byte Bazaar',
    'description' => 'Cables, chargers and desk tech.',
    'status' => 'active',
    'theme' => [
        'primary_color' => '#7c3aed',
        'on_color' => '#ffffff',
        'text_color' => '#6d28d9',
        'tint_color' => '#ece3fd',
        'face' => 'silkscreen',
        'bag' => ['handle' => 'box', 'width' => 176, 'height' => 152],
    ],
    'products' => [
        [
            'slug' => 'braided-usb-c-cable',
            'name' => 'Braided USB-C cable, 2 m',
            'description' => 'A braided USB-C to USB-C cable rated for 100 W charging.',
            'category' => 'cables-and-chargers',
            'featured' => 6,
            'variants' => [
                ['sku' => 'BYT-501-1', 'attributes' => ['Length' => '2 m'], 'price_cents' => 1500, 'compare_at_price_cents' => null, 'on_hand' => 40],
                ['sku' => 'BYT-501-2', 'attributes' => ['Length' => '3 m'], 'price_cents' => 1900, 'compare_at_price_cents' => null, 'on_hand' => 16],
            ],
        ],
        [
            'slug' => 'gan-charger-65-w',
            'name' => '65 W GaN charger',
            'description' => 'A compact two-port charger that powers a laptop and a phone.',
            'category' => 'cables-and-chargers',
            'variants' => [
                ['sku' => 'BYT-502-1', 'attributes' => [], 'price_cents' => 3900, 'compare_at_price_cents' => null, 'on_hand' => 15],
            ],
        ],
        [
            'slug' => 'heated-mug-warmer',
            'name' => 'Heated mug warmer',
            'description' => 'A desk coaster that keeps a mug at drinking temperature.',
            'category' => 'desk-tech',
            'variants' => [
                ['sku' => 'BYT-503-1', 'attributes' => [], 'price_cents' => 2400, 'compare_at_price_cents' => null, 'on_hand' => 9],
            ],
        ],
        [
            'slug' => 'quiet-wireless-mouse',
            'name' => 'Quiet wireless mouse',
            'description' => 'A silent-click mouse that pairs with two devices.',
            'category' => 'desk-tech',
            'variants' => [
                ['sku' => 'BYT-504-1', 'attributes' => ['Color' => 'Graphite'], 'price_cents' => 2900, 'compare_at_price_cents' => null, 'on_hand' => 12],
                ['sku' => 'BYT-504-2', 'attributes' => ['Color' => 'Chalk'], 'price_cents' => 2900, 'compare_at_price_cents' => null, 'on_hand' => 6],
            ],
        ],
        [
            'slug' => 'compact-mechanical-keyboard',
            'name' => 'Compact mechanical keyboard',
            'description' => 'A 75% keyboard with hot-swap switches and a USB-C cable.',
            'category' => 'desk-tech',
            'variants' => [
                ['sku' => 'BYT-505-1', 'attributes' => ['Switches' => 'Brown'], 'price_cents' => 8900, 'compare_at_price_cents' => 9900, 'on_hand' => 4],
                ['sku' => 'BYT-505-2', 'attributes' => ['Switches' => 'Red'], 'price_cents' => 8900, 'compare_at_price_cents' => 9900, 'on_hand' => 2],
            ],
        ],
        [
            'slug' => 'over-ear-headphones',
            'name' => 'Over-ear headphones',
            'description' => 'Closed-back headphones with 40 hours of battery.',
            'category' => 'audio',
            'variants' => [
                ['sku' => 'BYT-506-1', 'attributes' => [], 'price_cents' => 7900, 'compare_at_price_cents' => null, 'on_hand' => 5],
            ],
        ],
        [
            'slug' => 'usb-c-to-lightning-cable',
            'name' => 'USB-C to Lightning cable, 1 m',
            'description' => 'A braided cable for older phones and earbuds.',
            'category' => 'cables-and-chargers',
            'variants' => [
                ['sku' => 'BYT-507-1', 'attributes' => [], 'price_cents' => 1400, 'compare_at_price_cents' => null, 'on_hand' => 25],
            ],
        ],
        [
            'slug' => 'power-bank-10000-mah',
            'name' => '10,000 mAh power bank',
            'description' => 'A slim power bank that charges a phone about twice.',
            'category' => 'cables-and-chargers',
            'variants' => [
                ['sku' => 'BYT-508-1', 'attributes' => [], 'price_cents' => 3200, 'compare_at_price_cents' => null, 'on_hand' => 0],
            ],
        ],
        [
            'slug' => 'monitor-light-bar',
            'name' => 'LED monitor light bar',
            'description' => 'A light bar that sits on a monitor and lights only the desk.',
            'category' => 'desk-tech',
            'variants' => [
                ['sku' => 'BYT-509-1', 'attributes' => [], 'price_cents' => 4900, 'compare_at_price_cents' => null, 'on_hand' => 7],
            ],
        ],
        [
            'slug' => 'cable-tidy-kit',
            'name' => 'Cable tidy kit',
            'description' => 'Velcro ties, clips and a sleeve for the cables under a desk.',
            'category' => 'cables-and-chargers',
            'variants' => [
                ['sku' => 'BYT-510-1', 'attributes' => [], 'price_cents' => 900, 'compare_at_price_cents' => null, 'on_hand' => 30],
            ],
        ],
        [
            'slug' => 'travel-charger-4-ports',
            'name' => 'Travel charger, 4 ports',
            'description' => 'A four-port charger with plugs for most countries.',
            'category' => 'cables-and-chargers',
            'variants' => [
                ['sku' => 'BYT-511-1', 'attributes' => [], 'price_cents' => 4400, 'compare_at_price_cents' => null, 'on_hand' => 8],
            ],
        ],
        [
            'slug' => 'wired-earbuds',
            'name' => 'Wired earbuds',
            'description' => 'USB-C earbuds with an inline microphone.',
            'category' => 'audio',
            'variants' => [
                ['sku' => 'BYT-512-1', 'attributes' => [], 'price_cents' => 1900, 'compare_at_price_cents' => null, 'on_hand' => 18],
            ],
        ],
    ],
    'page' => [
        [
            'type' => 'featured_products',
            'props' => [
                'heading' => 'Most plugged in',
                'product_slugs' => ['braided-usb-c-cable', 'gan-charger-65-w', 'compact-mechanical-keyboard'],
            ],
        ],
        [
            'type' => 'product_grid',
            'props' => [
                'heading' => 'All the gear',
                'lede' => 'Filter by what you need to plug in.',
                'show_filter' => true,
            ],
        ],
        [
            'type' => 'hero',
            'props' => [
                'heading' => 'Desk tech that just works',
                'subheading' => 'Cables, chargers and small gadgets, tested on our own desks before they reach yours.',
            ],
        ],
        [
            'type' => 'newsletter_cta',
            'props' => [
                'heading' => 'Restock alerts',
                'body' => 'One email when sold-out gear is back. Nothing else.',
                'button_label' => 'Alert me',
            ],
        ],
    ],
];
