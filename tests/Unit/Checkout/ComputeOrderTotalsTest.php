<?php

use App\Domain\Checkout\Actions\ComputeOrderTotals;
use Tests\TestCase;

/*
 * Order totals without a discount (spec §8.2, FR-022). Boots the app only to read the platform
 * rates from config/commerce.php; no database.
 */

pest()->extend(TestCase::class);

describe('US1 FR-022 order totals', function () {
    it('computes shipping, tax, grand total and platform fee from the subtotal', function () {
        $totals = (new ComputeOrderTotals)->handle(28000);

        expect($totals)
            ->subtotalCents->toBe(28000)
            ->shippingCents->toBe(1500)
            ->taxCents->toBe(3920)
            ->grandTotalCents->toBe(33420)
            ->platformFeeCents->toBe(1400)
            ->taxRateBps->toBe(1400)
            ->platformFeeBps->toBe(500);
    });

    it('ships for free from the threshold on', function (int $subtotalCents, int $shippingCents) {
        expect((new ComputeOrderTotals)->handle($subtotalCents)->shippingCents)->toBe($shippingCents);
    })->with([
        'one cent below' => [29999, 1500],
        'at the threshold' => [30000, 0],
    ]);

    it('rounds tax and fee half up, once for the order', function (int $subtotalCents, int $taxCents, int $platformFeeCents) {
        expect((new ComputeOrderTotals)->handle($subtotalCents))
            ->taxCents->toBe($taxCents)
            ->platformFeeCents->toBe($platformFeeCents);
    })->with([
        // Three lines of 1.10 (tax 15.4 each) would give 45 if rounded per line.
        'three lines of 110' => [330, 46, 17],
        'tax 3.5 rounds up' => [25, 4, 1],
        'fee 0.5 rounds up' => [10, 1, 1],
        'below half rounds down' => [3, 0, 0],
    ]);
});
