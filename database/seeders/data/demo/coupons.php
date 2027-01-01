<?php

/*
 * The demo store's coupons: one active, one scheduled and one ended. The days count from the
 * moment of the restore.
 */
return [
    [
        'code' => 'WELCOME10',
        'type' => 'percentage',
        'percent_bps' => 1000,
        'min_subtotal_cents' => 3000,
        'usage_limit' => 100,
        'starts_in_days' => -44,
        'ends_in_days' => 45,
    ],
    [
        'code' => 'WEEKEND5',
        'type' => 'fixed',
        'amount_cents' => 500,
        'min_subtotal_cents' => null,
        'usage_limit' => null,
        'starts_in_days' => 7,
        'ends_in_days' => 37,
    ],
    [
        'code' => 'LAUNCH15',
        'type' => 'percentage',
        'percent_bps' => 1500,
        'min_subtotal_cents' => null,
        'usage_limit' => 50,
        'starts_in_days' => -44,
        'ends_in_days' => -30,
    ],
];
