<?php

return [
    'slug' => 'moss-and-mortar',
    'name' => 'Moss & Mortar',
    'description' => 'Houseplants in handmade clay pots.',
    'status' => 'active',
    'theme' => [
        'primary_color' => '#f4b6c2',
        'on_color' => '#4a1b28',
        'text_color' => '#a8324e',
        'tint_color' => '#fbe4e9',
        'face' => 'fredoka',
        'bag' => ['handle' => 'rope', 'width' => 142, 'height' => 186],
    ],
    'products' => [
        [
            'slug' => 'pothos-in-a-clay-pot',
            'name' => 'Pothos in a clay pot',
            'description' => 'A trailing golden pothos in a handmade clay pot.',
            'category' => 'houseplants',
            'featured' => 7,
            'variants' => [
                ['sku' => 'MSM-601-1', 'attributes' => ['Size' => 'Small'], 'price_cents' => 2200, 'compare_at_price_cents' => null, 'on_hand' => 10],
                ['sku' => 'MSM-601-2', 'attributes' => ['Size' => 'Large'], 'price_cents' => 3600, 'compare_at_price_cents' => null, 'on_hand' => 4],
            ],
        ],
        [
            'slug' => 'snake-plant-30-cm',
            'name' => 'Snake plant, 30 cm',
            'description' => 'A hardy snake plant that copes with low light.',
            'category' => 'houseplants',
            'variants' => [
                ['sku' => 'MSM-602-1', 'attributes' => [], 'price_cents' => 3200, 'compare_at_price_cents' => null, 'on_hand' => 6],
            ],
        ],
        [
            'slug' => 'copper-watering-can',
            'name' => 'Copper watering can',
            'description' => 'A 1.5 L copper can with a long, narrow spout.',
            'category' => 'garden-tools',
            'featured' => 8,
            'variants' => [
                ['sku' => 'MSM-603-1', 'attributes' => [], 'price_cents' => 2800, 'compare_at_price_cents' => null, 'on_hand' => 5],
            ],
        ],
        [
            'slug' => 'golden-barrel-cactus',
            'name' => 'Golden barrel cactus',
            'description' => 'A round cactus for a sunny sill.',
            'category' => 'houseplants',
            'variants' => [
                ['sku' => 'MSM-604-1', 'attributes' => [], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 9],
            ],
        ],
        [
            'slug' => 'monstera-40-cm',
            'name' => 'Monstera, 40 cm',
            'description' => 'A young monstera with its first split leaves.',
            'category' => 'houseplants',
            'variants' => [
                ['sku' => 'MSM-605-1', 'attributes' => [], 'price_cents' => 3800, 'compare_at_price_cents' => 4400, 'on_hand' => 3],
            ],
        ],
        [
            'slug' => 'hand-thrown-terracotta-pot',
            'name' => 'Hand-thrown terracotta pot',
            'description' => 'An unglazed pot with a drainage hole and a saucer.',
            'category' => 'garden-tools',
            'variants' => [
                ['sku' => 'MSM-606-1', 'attributes' => ['Diameter' => '12 cm'], 'price_cents' => 1600, 'compare_at_price_cents' => null, 'on_hand' => 12],
                ['sku' => 'MSM-606-2', 'attributes' => ['Diameter' => '18 cm'], 'price_cents' => 2400, 'compare_at_price_cents' => null, 'on_hand' => 7],
            ],
        ],
        [
            'slug' => 'ash-handled-trowel',
            'name' => 'Ash-handled trowel',
            'description' => 'A forged steel trowel with an ash handle.',
            'category' => 'garden-tools',
            'variants' => [
                ['sku' => 'MSM-607-1', 'attributes' => [], 'price_cents' => 2200, 'compare_at_price_cents' => null, 'on_hand' => 8],
            ],
        ],
        [
            'slug' => 'herb-seed-kit',
            'name' => 'Herb seed kit',
            'description' => 'Basil, parsley and chives, with three paper pots.',
            'category' => 'garden-tools',
            'variants' => [
                ['sku' => 'MSM-608-1', 'attributes' => [], 'price_cents' => 1200, 'compare_at_price_cents' => null, 'on_hand' => 20],
            ],
        ],
        [
            'slug' => 'zz-plant-35-cm',
            'name' => 'ZZ plant, 35 cm',
            'description' => 'Glossy leaves that need water only every few weeks.',
            'category' => 'houseplants',
            'variants' => [
                ['sku' => 'MSM-609-1', 'attributes' => [], 'price_cents' => 2900, 'compare_at_price_cents' => null, 'on_hand' => 0],
            ],
        ],
        [
            'slug' => 'mini-cactus-clay-cup',
            'name' => 'Mini cactus in a clay cup',
            'description' => 'A small cactus in a hand-pinched clay cup.',
            'category' => 'houseplants',
            'variants' => [
                ['sku' => 'MSM-610-1', 'attributes' => [], 'price_cents' => 1400, 'compare_at_price_cents' => null, 'on_hand' => 15],
            ],
        ],
        [
            'slug' => 'brass-plant-mister',
            'name' => 'Brass plant mister',
            'description' => 'A brass mister for ferns and other humid-loving plants.',
            'category' => 'garden-tools',
            'variants' => [
                ['sku' => 'MSM-611-1', 'attributes' => [], 'price_cents' => 2600, 'compare_at_price_cents' => null, 'on_hand' => 6],
            ],
        ],
    ],
    'page' => [
        [
            'type' => 'featured_products',
            'props' => [
                'heading' => 'Easy to keep alive',
                'product_slugs' => ['pothos-in-a-clay-pot', 'snake-plant-30-cm', 'golden-barrel-cactus'],
            ],
        ],
        [
            'type' => 'product_grid',
            'props' => [
                'heading' => 'Plants and tools',
                'show_filter' => true,
            ],
        ],
        [
            'type' => 'hero',
            'props' => [
                'heading' => 'Plants that come home potted',
                'subheading' => 'Houseplants grown in our greenhouse and potted in clay we throw ourselves, ready for your windowsill.',
            ],
        ],
        [
            'type' => 'text_image',
            'props' => [
                'heading' => 'From greenhouse to windowsill',
                'body' => implode("\n\n", [
                    'Every plant is grown on in our greenhouse for at least a season before it is potted. Each pot is thrown, fired and left unglazed outside so the clay can breathe.',
                    'Each order comes with a care card for that plant: light, water and what to do when the leaves start to droop.',
                ]),
            ],
        ],
        [
            'type' => 'newsletter_cta',
            'props' => [
                'heading' => 'Seasonal care notes',
                'body' => 'Four emails a year on what your plants need as the light changes.',
                'button_label' => 'Get the notes',
            ],
        ],
    ],
];
