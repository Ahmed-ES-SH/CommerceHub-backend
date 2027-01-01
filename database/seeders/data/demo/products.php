<?php

/*
 * The demo store's products. `on_hand` is the stock a shopper finds now; the units the sample
 * orders took are added to the first stock of each option. Photos are in photos/, from Unsplash
 * (free to use, https://unsplash.com/license), with the page each one comes from.
 */
return [
    [
        'slug' => 'hand-knit-wool-beanie',
        'name' => 'Hand-knit wool beanie',
        'description' => 'A soft, warm hat knitted by hand from a wool blend. It stretches to fit most heads.',
        'category' => 'hats-and-scarves',
        'photos' => [
            ['file' => 'knit-beanie-grey.jpg', 'alt' => 'A light grey knitted beanie lying on pale wood', 'source' => 'https://unsplash.com/photos/keXGJYv6Q2k'],
            ['file' => 'knit-beanie-blue.jpg', 'alt' => 'A blue knitted hat with a pom-pom lying on pale wood', 'source' => 'https://unsplash.com/photos/S-zDTLq_rqc'],
        ],
        'variants' => [
            ['sku' => 'DEMO-BEANIE-GREY', 'attributes' => ['Color' => 'Grey'], 'price_cents' => 3200, 'compare_at_price_cents' => null, 'on_hand' => 12],
            ['sku' => 'DEMO-BEANIE-BLUE', 'attributes' => ['Color' => 'Blue'], 'price_cents' => 3400, 'compare_at_price_cents' => null, 'on_hand' => 8],
        ],
    ],
    [
        'slug' => 'speckled-pasta-bowls',
        'name' => 'Speckled pasta bowls',
        'description' => 'Wide, shallow stoneware bowls with a speckled white glaze. Safe in the dishwasher.',
        'category' => 'bowls-and-plates',
        'photos' => [
            ['file' => 'stoneware-pasta-bowls.jpg', 'alt' => 'Four shallow speckled bowls, three of them stacked', 'source' => 'https://unsplash.com/photos/YA2E3d7a9Wo'],
        ],
        'variants' => [
            ['sku' => 'DEMO-BOWL-2', 'attributes' => ['Set' => 'Set of 2'], 'price_cents' => 4400, 'compare_at_price_cents' => null, 'on_hand' => 11],
            ['sku' => 'DEMO-BOWL-4', 'attributes' => ['Set' => 'Set of 4'], 'price_cents' => 8200, 'compare_at_price_cents' => 8800, 'on_hand' => 7],
        ],
    ],
    [
        'slug' => 'hand-pinched-stoneware-mug',
        'name' => 'Hand-pinched stoneware mug',
        'description' => 'A generous mug shaped by hand, with a matte finish and a handle that fits two fingers. Sold one at a time.',
        'category' => 'mugs-and-cups',
        'photos' => [
            ['file' => 'stoneware-mugs.jpg', 'alt' => 'Four hand-shaped pale stoneware mugs stacked on top of each other', 'source' => 'https://unsplash.com/photos/u_jt9A7FADk'],
        ],
        'variants' => [
            ['sku' => 'DEMO-MUG', 'attributes' => [], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 24],
        ],
    ],
    [
        'slug' => 'red-clay-teapot',
        'name' => 'Red clay teapot',
        'description' => 'A small unglazed teapot for loose leaf tea. It holds about two cups.',
        'category' => 'teaware',
        'photos' => [
            ['file' => 'clay-teapot.jpg', 'alt' => 'A round red clay teapot on a dark wooden tray', 'source' => 'https://unsplash.com/photos/brown-ceramic-teapot-on-brown-wooden-table-7c4lkKgnOko'],
        ],
        'variants' => [
            ['sku' => 'DEMO-TEAPOT', 'attributes' => [], 'price_cents' => 5400, 'compare_at_price_cents' => null, 'on_hand' => 3],
        ],
    ],
    [
        'slug' => 'hand-built-clay-vase',
        'name' => 'Hand-built clay vase',
        'description' => 'A sandy clay vase built by hand, for dried stems or on its own. Choose the shape you like.',
        'category' => 'home-decor',
        'photos' => [
            ['file' => 'clay-vases.jpg', 'alt' => 'Three sandy clay vases of different shapes on a plinth', 'source' => 'https://unsplash.com/photos/zeGT9j4ltRA'],
        ],
        // A new arrival that no sample order holds, waiting for the admin to feature it.
        'featured_requested_days_ago' => 2,
        'variants' => [
            ['sku' => 'DEMO-VASE-SHOULDER', 'attributes' => ['Shape' => 'Shouldered'], 'price_cents' => 6500, 'compare_at_price_cents' => null, 'on_hand' => 6],
            ['sku' => 'DEMO-VASE-TALL', 'attributes' => ['Shape' => 'Tall'], 'price_cents' => 4800, 'compare_at_price_cents' => null, 'on_hand' => 9],
            ['sku' => 'DEMO-VASE-ROUND', 'attributes' => ['Shape' => 'Round'], 'price_cents' => 7200, 'compare_at_price_cents' => null, 'on_hand' => 6],
        ],
    ],
    [
        'slug' => 'zebra-haworthia',
        'name' => 'Zebra haworthia in a mint pot',
        'description' => 'A small striped succulent that is happy on a bright desk and needs little water.',
        'category' => 'houseplants',
        'photos' => [
            ['file' => 'haworthia-pot.jpg', 'alt' => 'A striped succulent in a mint green pot', 'source' => 'https://unsplash.com/photos/green-succulent-in-teal-ceramic-vase-miziNqvJx5M'],
        ],
        'variants' => [
            ['sku' => 'DEMO-PLANT', 'attributes' => [], 'price_cents' => 1400, 'compare_at_price_cents' => null, 'on_hand' => 18],
        ],
    ],
    [
        'slug' => 'spiral-sketchbook',
        'name' => 'Spiral sketchbook',
        'description' => 'Eighty sheets of heavy plain paper that lie flat on a wire spiral.',
        'category' => 'notebooks',
        'photos' => [
            ['file' => 'spiral-sketchbook.jpg', 'alt' => 'A spiral-bound sketchbook on dark wood', 'source' => 'https://unsplash.com/photos/dgVSuJu58C0'],
        ],
        'variants' => [
            ['sku' => 'DEMO-BOOK-A5', 'attributes' => ['Size' => 'A5'], 'price_cents' => 1200, 'compare_at_price_cents' => null, 'on_hand' => 20],
            ['sku' => 'DEMO-BOOK-A4', 'attributes' => ['Size' => 'A4'], 'price_cents' => 1800, 'compare_at_price_cents' => null, 'on_hand' => 14],
        ],
    ],
    [
        'slug' => 'colored-pencils-set-of-12',
        'name' => 'Colored pencils, set of 12',
        'description' => 'Twelve soft colored pencils with a strong lead, ready sharpened.',
        'category' => 'pens-and-pencils',
        'photos' => [
            ['file' => 'colored-pencils.jpg', 'alt' => 'Sharpened colored pencils against a dark background', 'source' => 'https://unsplash.com/photos/-MDJDYKQz6E'],
        ],
        'variants' => [
            ['sku' => 'DEMO-PENCILS', 'attributes' => [], 'price_cents' => 1600, 'compare_at_price_cents' => null, 'on_hand' => 0],
        ],
    ],
];
