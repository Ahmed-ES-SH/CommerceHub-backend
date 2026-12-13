<?php

use App\Domain\Cart\Support\CartHash;

/*
 * `orders.cart_hash` (data-model.md §Order, research R19): decides whether a second checkout
 * reuses the pending order. In-memory only: no database, no app boot.
 */

describe('US1 FR-023 Order.cart_hash', function () {
    it('is the SHA-256 of the canonical cart line list', function (array $quantities, ?string $couponCode, string $canonical) {
        expect(CartHash::of($quantities, $couponCode))->toBe(hash('sha256', $canonical));
    })->with([
        'one line' => [[10 => 2], null, '10:2|coupon:'],
        'lines sorted by variant id as numbers' => [[10 => 2, 9 => 1], null, '9:1|10:2|coupon:'],
        'coupon code upper-cased' => [[10 => 2], 'save10', '10:2|coupon:SAVE10'],
    ]);

    it('does not depend on the order of the lines', function () {
        expect(CartHash::of([7 => 1, 3 => 4]))->toBe(CartHash::of([3 => 4, 7 => 1]));
    });

    it('changes with the cart', function (array $quantities, ?string $couponCode) {
        expect(CartHash::of($quantities, $couponCode))->not->toBe(CartHash::of([10 => 2]));
    })->with([
        'another quantity' => [[10 => 3], null],
        'another variant' => [[11 => 2], null],
        'an extra line' => [[10 => 2, 11 => 1], null],
        'a coupon' => [[10 => 2], 'SAVE10'],
    ]);
});
