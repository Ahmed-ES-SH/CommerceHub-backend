<?php

/*
 * The demo store's sample orders. `hours_ago` is when the order was placed, counted back from the
 * restore. `ends` is where it stands now: a delivery step, `cancelled` (and refunded) or
 * `expired`. Two orders at least a day apart never change the same stock at once, so the recorded
 * stock totals read in the order of their times.
 */
return [
    ['buyer' => 'mona', 'hours_ago' => 39 * 24 + 5, 'ends' => 'delivered', 'lines' => ['DEMO-BEANIE-GREY' => 1, 'DEMO-MUG' => 2]],
    ['buyer' => 'omar', 'hours_ago' => 36 * 24 + 2, 'ends' => 'delivered', 'lines' => ['DEMO-BOWL-4' => 1]],
    ['buyer' => 'sara', 'hours_ago' => 33 * 24 + 8, 'ends' => 'delivered', 'lines' => ['DEMO-PENCILS' => 2, 'DEMO-BOOK-A5' => 1]],
    ['buyer' => 'youssef', 'hours_ago' => 29 * 24 + 1, 'ends' => 'delivered', 'lines' => ['DEMO-TEAPOT' => 1, 'DEMO-PLANT' => 2], 'coupon' => 'WELCOME10'],
    ['buyer' => 'nour', 'hours_ago' => 26 * 24 + 6, 'ends' => 'delivered', 'lines' => ['DEMO-TEAPOT' => 1, 'DEMO-MUG' => 4]],
    ['buyer' => 'karim', 'hours_ago' => 22 * 24 + 3, 'ends' => 'cancelled', 'lines' => ['DEMO-BEANIE-BLUE' => 2]],
    ['buyer' => 'customer', 'hours_ago' => 19 * 24 + 4, 'ends' => 'delivered', 'lines' => ['DEMO-MUG' => 2, 'DEMO-PLANT' => 1]],
    ['buyer' => 'omar', 'hours_ago' => 15 * 24 + 7, 'ends' => 'delivered', 'lines' => ['DEMO-BOOK-A4' => 2, 'DEMO-PENCILS' => 1]],
    ['buyer' => 'mona', 'hours_ago' => 11 * 24 + 2, 'ends' => 'delivered', 'lines' => ['DEMO-BOWL-2' => 1, 'DEMO-MUG' => 2], 'coupon' => 'WELCOME10'],
    ['buyer' => 'sara', 'hours_ago' => 6 * 24 + 5, 'ends' => 'shipped', 'lines' => ['DEMO-BOWL-4' => 3, 'DEMO-TEAPOT' => 2]],
    ['buyer' => 'karim', 'hours_ago' => 4 * 24 + 9, 'ends' => 'expired', 'lines' => ['DEMO-PLANT' => 1]],
    ['buyer' => 'youssef', 'hours_ago' => 3 * 24 + 1, 'ends' => 'processing', 'lines' => ['DEMO-BEANIE-BLUE' => 1, 'DEMO-BOOK-A5' => 2]],
    ['buyer' => 'customer', 'hours_ago' => 26, 'ends' => 'unfulfilled', 'lines' => ['DEMO-BEANIE-GREY' => 1]],
    ['buyer' => 'nour', 'hours_ago' => 2, 'ends' => 'unfulfilled', 'lines' => ['DEMO-MUG' => 1, 'DEMO-PLANT' => 2]],
];
