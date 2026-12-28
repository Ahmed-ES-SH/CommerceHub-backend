<?php

return [
    'slug' => 'salt-lane-tea',
    'name' => 'Salt Lane Tea',
    'description' => 'Loose-leaf green and black teas.',
    'status' => 'active',
    'theme' => [
        'primary_color' => '#c9e4ca',
        'on_color' => '#1c3b22',
        'text_color' => '#2f6b3a',
        'tint_color' => '#e8f3e8',
        'face' => 'young-serif',
        'bag' => ['handle' => 'rope', 'width' => 136, 'height' => 168],
    ],
    'products' => [
        [
            'slug' => 'sencha-100-g-tin',
            'name' => 'Sencha, 100 g tin',
            'description' => 'A bright, grassy first-flush sencha from Shizuoka.',
            'category' => 'tea',
            'featured' => 2,
            'variants' => [
                ['sku' => 'SLT-201-1', 'attributes' => [], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 24],
            ],
        ],
        [
            'slug' => 'assam-breakfast',
            'name' => 'Assam breakfast, 250 g',
            'description' => 'A malty Assam that takes milk well.',
            'category' => 'tea',
            'variants' => [
                ['sku' => 'SLT-202-1', 'attributes' => ['Weight' => '250 g'], 'price_cents' => 2200, 'compare_at_price_cents' => null, 'on_hand' => 18],
                ['sku' => 'SLT-202-2', 'attributes' => ['Weight' => '500 g'], 'price_cents' => 3900, 'compare_at_price_cents' => null, 'on_hand' => 6],
            ],
        ],
        [
            'slug' => 'celadon-tea-mug',
            'name' => 'Celadon tea mug',
            'description' => 'A pale green glazed mug with a wide lip for tea.',
            'category' => 'teaware',
            'variants' => [
                ['sku' => 'SLT-203-1', 'attributes' => [], 'price_cents' => 1900, 'compare_at_price_cents' => null, 'on_hand' => 9],
            ],
        ],
        [
            'slug' => 'genmaicha',
            'name' => 'Genmaicha, 100 g',
            'description' => 'Green tea with toasted brown rice.',
            'category' => 'tea',
            'variants' => [
                ['sku' => 'SLT-204-1', 'attributes' => [], 'price_cents' => 1600, 'compare_at_price_cents' => null, 'on_hand' => 15],
            ],
        ],
        [
            'slug' => 'earl-grey-100-g-tin',
            'name' => 'Earl Grey with bergamot, 100 g tin',
            'description' => 'A black tea scented with cold-pressed bergamot.',
            'category' => 'tea',
            'variants' => [
                ['sku' => 'SLT-205-1', 'attributes' => [], 'price_cents' => 1700, 'compare_at_price_cents' => null, 'on_hand' => 20],
            ],
        ],
        [
            'slug' => 'jasmine-pearls',
            'name' => 'Jasmine pearls, 50 g',
            'description' => 'Hand-rolled green tea pearls scented with jasmine.',
            'category' => 'tea',
            'variants' => [
                ['sku' => 'SLT-206-1', 'attributes' => [], 'price_cents' => 2400, 'compare_at_price_cents' => null, 'on_hand' => 7],
            ],
        ],
        [
            'slug' => 'whole-chamomile',
            'name' => 'Whole chamomile flowers, 80 g',
            'description' => 'Whole chamomile flowers for a caffeine-free evening cup.',
            'category' => 'tea',
            'variants' => [
                ['sku' => 'SLT-207-1', 'attributes' => [], 'price_cents' => 1400, 'compare_at_price_cents' => null, 'on_hand' => 13],
            ],
        ],
        [
            'slug' => 'cast-iron-teapot',
            'name' => 'Cast-iron teapot, 0.8 L',
            'description' => 'An enamel-lined cast-iron teapot with a steel infuser.',
            'category' => 'teaware',
            'variants' => [
                ['sku' => 'SLT-208-1', 'attributes' => [], 'price_cents' => 5600, 'compare_at_price_cents' => 6400, 'on_hand' => 3],
            ],
        ],
        [
            'slug' => 'glass-tea-caddy',
            'name' => 'Glass tea caddy',
            'description' => 'An airtight glass jar with a cork-lined lid.',
            'category' => 'teaware',
            'variants' => [
                ['sku' => 'SLT-209-1', 'attributes' => [], 'price_cents' => 1500, 'compare_at_price_cents' => null, 'on_hand' => 16],
            ],
        ],
        [
            'slug' => 'five-tea-sampler',
            'name' => 'Five-tea sampler',
            'description' => 'Five 20 g pouches, from green to smoky black.',
            'category' => 'tea',
            'variants' => [
                ['sku' => 'SLT-210-1', 'attributes' => [], 'price_cents' => 2800, 'compare_at_price_cents' => null, 'on_hand' => 10],
            ],
        ],
        [
            'slug' => 'hojicha',
            'name' => 'Hojicha roasted green, 100 g',
            'description' => 'A roasted green tea, low in caffeine and nutty.',
            'category' => 'tea',
            'variants' => [
                ['sku' => 'SLT-211-1', 'attributes' => [], 'price_cents' => 1700, 'compare_at_price_cents' => null, 'on_hand' => 0],
            ],
        ],
        [
            'slug' => 'tea-for-one-teapot',
            'name' => 'Tea-for-one teapot',
            'description' => 'A small teapot that sits on its own cup.',
            'category' => 'teaware',
            'variants' => [
                ['sku' => 'SLT-212-1', 'attributes' => [], 'price_cents' => 3800, 'compare_at_price_cents' => null, 'on_hand' => 5],
            ],
        ],
    ],
    'page' => [
        [
            'type' => 'featured_products',
            'props' => [
                'heading' => 'On the counter',
                'product_slugs' => ['sencha-100-g-tin', 'jasmine-pearls', 'cast-iron-teapot'],
            ],
        ],
        [
            'type' => 'product_grid',
            'props' => [
                'heading' => 'The whole tea shelf',
                'lede' => 'Teas, teapots and a few cups to drink from.',
                'show_filter' => true,
            ],
        ],
        [
            'type' => 'hero',
            'props' => [
                'heading' => 'Loose leaf, weighed by hand',
                'subheading' => 'Green and black teas from six small gardens, packed in tins and pouches the week they arrive.',
            ],
        ],
        [
            'type' => 'text_image',
            'props' => [
                'heading' => 'Brew it slowly',
                'body' => implode("\n\n", [
                    'Every tea we sell comes with its own brewing note: how hot, how long and how many times the leaves will take water again. Most of our greens are good for three pots.',
                    "We buy small lots from gardens we know by name, so the list changes with the seasons. When a tea runs out, it is gone until next year's picking.",
                ]),
            ],
        ],
        [
            'type' => 'newsletter_cta',
            'props' => [
                'heading' => 'First flush, first to know',
                'body' => 'A note each season when the new harvest lands. Brewing tips included.',
                'button_label' => 'Join the list',
            ],
        ],
    ],
];
