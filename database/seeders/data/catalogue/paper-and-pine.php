<?php

return [
    'slug' => 'paper-and-pine',
    'name' => 'Paper & Pine',
    'description' => 'Notebooks, pens and desk goods.',
    'status' => 'active',
    'theme' => [
        'primary_color' => '#2e3a59',
        'on_color' => '#ffffff',
        'text_color' => '#2e3a59',
        'tint_color' => '#e0e4ef',
        'face' => 'courier-prime',
        'bag' => ['handle' => 'twist', 'width' => 140, 'height' => 214],
    ],
    'products' => [
        [
            'slug' => 'field-notebook-dot-grid',
            'name' => 'Field notebook, dot grid',
            'description' => 'A stitched notebook with 96 pages of 5 mm dot grid.',
            'category' => 'notebooks',
            'featured' => 5,
            'variants' => [
                ['sku' => 'PNP-401-1', 'attributes' => ['Size' => 'A5'], 'price_cents' => 1200, 'compare_at_price_cents' => null, 'on_hand' => 30],
                ['sku' => 'PNP-401-2', 'attributes' => ['Size' => 'A4'], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 14],
            ],
        ],
        [
            'slug' => 'brass-bolt-action-pen',
            'name' => 'Brass bolt-action pen',
            'description' => 'A solid brass pen with a bolt-action click and a refillable cartridge.',
            'category' => 'pens-and-pencils',
            'variants' => [
                ['sku' => 'PNP-402-1', 'attributes' => [], 'price_cents' => 3400, 'compare_at_price_cents' => null, 'on_hand' => 8],
            ],
        ],
        [
            'slug' => 'enamel-pencil-mug',
            'name' => 'Enamel pencil mug',
            'description' => 'An enamel mug for pens and pencils on the desk.',
            'category' => 'desk',
            'variants' => [
                ['sku' => 'PNP-403-1', 'attributes' => [], 'price_cents' => 1400, 'compare_at_price_cents' => null, 'on_hand' => 15],
            ],
        ],
        [
            'slug' => 'clothbound-lined-journal',
            'name' => 'Clothbound lined journal',
            'description' => 'A lay-flat journal with 192 lined pages and a cloth cover.',
            'category' => 'notebooks',
            'variants' => [
                ['sku' => 'PNP-404-1', 'attributes' => ['Cover' => 'Pine'], 'price_cents' => 2600, 'compare_at_price_cents' => null, 'on_hand' => 9],
                ['sku' => 'PNP-404-2', 'attributes' => ['Cover' => 'Rust'], 'price_cents' => 2600, 'compare_at_price_cents' => null, 'on_hand' => 4],
            ],
        ],
        [
            'slug' => 'cedar-pencils-set-of-6',
            'name' => 'Cedar pencils, set of 6',
            'description' => 'Six HB pencils in unfinished cedar.',
            'category' => 'pens-and-pencils',
            'variants' => [
                ['sku' => 'PNP-405-1', 'attributes' => [], 'price_cents' => 900, 'compare_at_price_cents' => null, 'on_hand' => 40],
            ],
        ],
        [
            'slug' => 'steel-ruler-30-cm',
            'name' => 'Steel ruler, 30 cm',
            'description' => 'A stainless ruler with metric and imperial scales.',
            'category' => 'desk',
            'variants' => [
                ['sku' => 'PNP-406-1', 'attributes' => [], 'price_cents' => 1100, 'compare_at_price_cents' => null, 'on_hand' => 18],
            ],
        ],
        [
            'slug' => 'letter-paper-and-envelopes',
            'name' => 'Letter paper and envelopes',
            'description' => 'Twenty sheets of cotton paper and ten matching envelopes.',
            'category' => 'notebooks',
            'variants' => [
                ['sku' => 'PNP-407-1', 'attributes' => [], 'price_cents' => 1600, 'compare_at_price_cents' => null, 'on_hand' => 12],
            ],
        ],
        [
            'slug' => 'demonstrator-fountain-pen',
            'name' => 'Demonstrator fountain pen',
            'description' => 'A clear fountain pen with a fine steel nib and a converter.',
            'category' => 'pens-and-pencils',
            'variants' => [
                ['sku' => 'PNP-408-1', 'attributes' => ['Nib' => 'Fine'], 'price_cents' => 4200, 'compare_at_price_cents' => 4800, 'on_hand' => 5],
                ['sku' => 'PNP-408-2', 'attributes' => ['Nib' => 'Medium'], 'price_cents' => 4200, 'compare_at_price_cents' => 4800, 'on_hand' => 3],
            ],
        ],
        [
            'slug' => 'clamp-desk-lamp',
            'name' => 'Clamp desk lamp',
            'description' => 'A steel lamp that clamps to the edge of a desk or shelf.',
            'category' => 'desk',
            'variants' => [
                ['sku' => 'PNP-409-1', 'attributes' => [], 'price_cents' => 6800, 'compare_at_price_cents' => null, 'on_hand' => 2],
            ],
        ],
        [
            'slug' => 'pocket-notebooks-3-pack',
            'name' => 'Pocket notebooks, 3 pack',
            'description' => 'Three slim pocket notebooks, plain, lined and grid.',
            'category' => 'notebooks',
            'variants' => [
                ['sku' => 'PNP-410-1', 'attributes' => [], 'price_cents' => 1500, 'compare_at_price_cents' => null, 'on_hand' => 25],
            ],
        ],
        [
            'slug' => 'gel-pens-4-colors',
            'name' => 'Gel pens, 4 colors',
            'description' => 'Four 0.5 mm gel pens in black, blue, red and green.',
            'category' => 'pens-and-pencils',
            'variants' => [
                ['sku' => 'PNP-411-1', 'attributes' => [], 'price_cents' => 1000, 'compare_at_price_cents' => null, 'on_hand' => 0],
            ],
        ],
        [
            'slug' => 'concrete-pen-pot',
            'name' => 'Concrete pen pot',
            'description' => 'A cast concrete pot with a cork base.',
            'category' => 'desk',
            'variants' => [
                ['sku' => 'PNP-412-1', 'attributes' => [], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 7],
            ],
        ],
    ],
    'page' => [
        [
            'type' => 'featured_products',
            'props' => [
                'heading' => 'Staff picks',
                'product_slugs' => ['field-notebook-dot-grid', 'demonstrator-fountain-pen', 'cedar-pencils-set-of-6'],
            ],
        ],
        [
            'type' => 'product_grid',
            'props' => [
                'heading' => 'On the desk',
                'show_filter' => true,
            ],
        ],
        [
            'type' => 'hero',
            'props' => [
                'heading' => 'Good paper, honest pens',
                'subheading' => 'Notebooks, pens and desk goods we use ourselves, chosen for paper that takes fountain-pen ink without a fight.',
            ],
        ],
        [
            'type' => 'text_image',
            'props' => [
                'heading' => 'Why paper still matters',
                'body' => "We test every notebook with a broad fountain-pen nib before it goes on the shelf. If the ink feathers or shows through, we don't stock it.",
            ],
        ],
        [
            'type' => 'newsletter_cta',
            'props' => [
                'heading' => 'Letters from the desk',
                'body' => 'A monthly note on new paper, pens worth trying and how we use them.',
                'button_label' => 'Subscribe',
            ],
        ],
    ],
];
