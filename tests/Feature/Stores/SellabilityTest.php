<?php

use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;

/*
 * Store::canSell() and the sellable() scope are the only two places the sellability rule is
 * written (FR-007, data-model.md §Store). They must agree; sellable() additionally hides sandbox
 * copies from every public list.
 */

dataset('store sellability combinations', function () {
    foreach (StoreStatus::cases() as $status) {
        foreach ([true, false] as $isSandbox) {
            $label = sprintf('%s, %s', $status->value, $isSandbox ? 'sandbox' : 'real');

            yield $label => [$status, $isSandbox];
        }
    }
});

describe('FR-007 store sellability', function () {
    it('lists a store as sellable exactly when canSell() holds and it is not a sandbox', function (StoreStatus $status, bool $isSandbox) {
        $store = Store::factory()->create([
            'status' => $status,
            'reviewed_at' => $status === StoreStatus::Pending ? null : now(),
            'rejection_reason' => $status === StoreStatus::Rejected ? 'Incomplete.' : null,
            'is_sandbox' => $isSandbox,
        ]);

        $isListed = Store::query()->sellable()->whereKey($store->id)->exists();

        expect($store->canSell())->toBe($status === StoreStatus::Active)
            ->and($isListed)->toBe($store->canSell() && ! $isSandbox);
    })->with('store sellability combinations');
});
