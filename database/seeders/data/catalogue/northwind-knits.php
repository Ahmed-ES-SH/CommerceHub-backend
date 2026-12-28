<?php

return [
    'slug' => 'northwind-knits',
    'name' => 'Northwind Knits',
    'description' => 'Merino knitwear, made in small runs.',
    'status' => 'active',
    'theme' => [
        'primary_color' => '#0f766e',
        'on_color' => '#ffffff',
        'text_color' => '#0e6f67',
        'tint_color' => '#d5ece8',
        'face' => 'zilla-slab',
        'bag' => ['handle' => 'tote', 'width' => 168, 'height' => 200],
    ],
    'products' => [
        [
            'slug' => 'merino-hoodie',
            'name' => 'Merino hoodie',
            'description' => 'A midweight merino hoodie with a deep hood and a kangaroo pocket.',
            'category' => 'knitwear',
            'featured' => 1,
            'variants' => [
                ['sku' => 'NWK-101-1', 'attributes' => ['Color' => 'Oat', 'Size' => 'S'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 4],
                ['sku' => 'NWK-101-2', 'attributes' => ['Color' => 'Oat', 'Size' => 'M'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 9],
                ['sku' => 'NWK-101-3', 'attributes' => ['Color' => 'Oat', 'Size' => 'L'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 6],
                ['sku' => 'NWK-101-4', 'attributes' => ['Color' => 'Oat', 'Size' => 'XL'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 0],
                ['sku' => 'NWK-101-5', 'attributes' => ['Color' => 'Moss', 'Size' => 'S'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 4],
                ['sku' => 'NWK-101-6', 'attributes' => ['Color' => 'Moss', 'Size' => 'M'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 9],
                ['sku' => 'NWK-101-7', 'attributes' => ['Color' => 'Moss', 'Size' => 'L'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 6],
                ['sku' => 'NWK-101-8', 'attributes' => ['Color' => 'Moss', 'Size' => 'XL'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 0],
                ['sku' => 'NWK-101-9', 'attributes' => ['Color' => 'Charcoal', 'Size' => 'S'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 4],
                ['sku' => 'NWK-101-10', 'attributes' => ['Color' => 'Charcoal', 'Size' => 'M'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 9],
                ['sku' => 'NWK-101-11', 'attributes' => ['Color' => 'Charcoal', 'Size' => 'L'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 6],
                ['sku' => 'NWK-101-12', 'attributes' => ['Color' => 'Charcoal', 'Size' => 'XL'], 'price_cents' => 6400, 'compare_at_price_cents' => 7800, 'on_hand' => 0],
            ],
        ],
        [
            'slug' => 'ribbed-wool-beanie',
            'name' => 'Ribbed wool beanie',
            'description' => 'A close-fitting beanie in a two-by-two rib with a deep turn-up.',
            'category' => 'hats-and-scarves',
            'variants' => [
                ['sku' => 'NWK-102-1', 'attributes' => ['Color' => 'Oat'], 'price_cents' => 2800, 'compare_at_price_cents' => null, 'on_hand' => 12],
                ['sku' => 'NWK-102-2', 'attributes' => ['Color' => 'Moss'], 'price_cents' => 2800, 'compare_at_price_cents' => null, 'on_hand' => 7],
                ['sku' => 'NWK-102-3', 'attributes' => ['Color' => 'Charcoal'], 'price_cents' => 2800, 'compare_at_price_cents' => null, 'on_hand' => 3],
            ],
        ],
        [
            'slug' => 'lambswool-scarf',
            'name' => 'Lambswool scarf',
            'description' => 'A long, soft lambswool scarf, brushed after weaving.',
            'category' => 'hats-and-scarves',
            'variants' => [
                ['sku' => 'NWK-103-1', 'attributes' => [], 'price_cents' => 3600, 'compare_at_price_cents' => null, 'on_hand' => 10],
            ],
        ],
        [
            'slug' => 'cable-knit-cardigan',
            'name' => 'Cable-knit cardigan',
            'description' => 'A heavy cable-knit cardigan with horn buttons.',
            'category' => 'knitwear',
            'variants' => [
                ['sku' => 'NWK-104-1', 'attributes' => ['Size' => 'S'], 'price_cents' => 8800, 'compare_at_price_cents' => null, 'on_hand' => 2],
                ['sku' => 'NWK-104-2', 'attributes' => ['Size' => 'M'], 'price_cents' => 8800, 'compare_at_price_cents' => null, 'on_hand' => 5],
                ['sku' => 'NWK-104-3', 'attributes' => ['Size' => 'L'], 'price_cents' => 8800, 'compare_at_price_cents' => null, 'on_hand' => 5],
                ['sku' => 'NWK-104-4', 'attributes' => ['Size' => 'XL'], 'price_cents' => 8800, 'compare_at_price_cents' => null, 'on_hand' => 1],
            ],
        ],
        [
            'slug' => 'merino-crew-socks',
            'name' => 'Merino crew socks, 2 pairs',
            'description' => 'Cushioned merino crew socks with a reinforced heel and toe.',
            'category' => 'socks-and-gloves',
            'variants' => [
                ['sku' => 'NWK-105-1', 'attributes' => ['Size' => 'S'], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 14],
                ['sku' => 'NWK-105-2', 'attributes' => ['Size' => 'M'], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 20],
                ['sku' => 'NWK-105-3', 'attributes' => ['Size' => 'L'], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 9],
            ],
        ],
        [
            'slug' => 'fingerless-mittens',
            'name' => 'Fingerless mittens',
            'description' => 'Fingerless mittens with a fold-over top for cold mornings.',
            'category' => 'socks-and-gloves',
            'variants' => [
                ['sku' => 'NWK-106-1', 'attributes' => [], 'price_cents' => 2400, 'compare_at_price_cents' => null, 'on_hand' => 11],
            ],
        ],
        [
            'slug' => 'wool-throw-blanket',
            'name' => 'Wool throw blanket',
            'description' => 'A fringed throw in undyed wool, 130 × 170 cm.',
            'category' => 'knitwear',
            'variants' => [
                ['sku' => 'NWK-107-1', 'attributes' => [], 'price_cents' => 9600, 'compare_at_price_cents' => 11000, 'on_hand' => 4],
            ],
        ],
        [
            'slug' => 'alpaca-bobble-hat',
            'name' => 'Alpaca bobble hat',
            'description' => 'A soft alpaca blend hat with a removable bobble.',
            'category' => 'hats-and-scarves',
            'variants' => [
                ['sku' => 'NWK-108-1', 'attributes' => [], 'price_cents' => 3200, 'compare_at_price_cents' => null, 'on_hand' => 6],
            ],
        ],
        [
            'slug' => 'chunky-knit-snood',
            'name' => 'Chunky knit snood',
            'description' => 'A chunky snood that loops twice round the neck.',
            'category' => 'hats-and-scarves',
            'variants' => [
                ['sku' => 'NWK-109-1', 'attributes' => [], 'price_cents' => 3000, 'compare_at_price_cents' => null, 'on_hand' => 8],
            ],
        ],
        [
            'slug' => 'lined-wool-mittens',
            'name' => 'Lined wool mittens',
            'description' => 'Wool mittens lined with fleece, with a long cuff.',
            'category' => 'socks-and-gloves',
            'variants' => [
                ['sku' => 'NWK-110-1', 'attributes' => ['Size' => 'S/M'], 'price_cents' => 2900, 'compare_at_price_cents' => null, 'on_hand' => 5],
                ['sku' => 'NWK-110-2', 'attributes' => ['Size' => 'M/L'], 'price_cents' => 2900, 'compare_at_price_cents' => null, 'on_hand' => 0],
            ],
        ],
        [
            'slug' => 'ragg-wool-boot-socks',
            'name' => 'Ragg wool boot socks',
            'description' => 'Thick ragg wool socks for boots and long walks.',
            'category' => 'socks-and-gloves',
            'variants' => [
                ['sku' => 'NWK-111-1', 'attributes' => ['Size' => 'M'], 'price_cents' => 1600, 'compare_at_price_cents' => null, 'on_hand' => 12],
                ['sku' => 'NWK-111-2', 'attributes' => ['Size' => 'L'], 'price_cents' => 1600, 'compare_at_price_cents' => null, 'on_hand' => 10],
            ],
        ],
        [
            'slug' => 'merino-quarter-zip',
            'name' => 'Merino quarter-zip',
            'description' => 'A fine-gauge merino pullover with a quarter zip.',
            'category' => 'knitwear',
            'variants' => [
                ['sku' => 'NWK-112-1', 'attributes' => ['Size' => 'S'], 'price_cents' => 7200, 'compare_at_price_cents' => null, 'on_hand' => 3],
                ['sku' => 'NWK-112-2', 'attributes' => ['Size' => 'M'], 'price_cents' => 7200, 'compare_at_price_cents' => null, 'on_hand' => 4],
                ['sku' => 'NWK-112-3', 'attributes' => ['Size' => 'L'], 'price_cents' => 7200, 'compare_at_price_cents' => null, 'on_hand' => 0],
                ['sku' => 'NWK-112-4', 'attributes' => ['Size' => 'XL'], 'price_cents' => 7200, 'compare_at_price_cents' => null, 'on_hand' => 2],
            ],
        ],
    ],
    'page' => [
        [
            'type' => 'featured_products',
            'props' => [
                'heading' => 'On the needles this month',
                'product_slugs' => ['merino-hoodie', 'lambswool-scarf', 'ribbed-wool-beanie'],
            ],
        ],
        [
            'type' => 'product_grid',
            'props' => [
                'heading' => 'Everything we knit',
                'show_filter' => true,
            ],
        ],
        [
            'type' => 'hero',
            'props' => [
                'heading' => 'Wool that outlasts the winter',
                'subheading' => 'Merino and lambswool knitwear, made in runs of forty on two old machines in a mill town by the sea.',
            ],
        ],
        [
            'type' => 'text_image',
            'props' => [
                'heading' => 'Small runs, on purpose',
                'body' => implode("\n\n", [
                    'We started Northwind with one second-hand knitting machine and a box of undyed merino. Four years on we have two machines and still knit every piece to order in small batches.',
                    'Small runs mean less waste and the odd colour that never comes back. If you miss one, write to us and we will tell you when the next batch is on the needles.',
                ]),
            ],
        ],
        [
            'type' => 'newsletter_cta',
            'props' => [
                'heading' => 'Hear when a batch is ready',
                'body' => 'One short email when new colours come off the machine. No more than twice a month.',
                'button_label' => 'Sign me up',
            ],
        ],
    ],
];
