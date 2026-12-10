<?php

use App\Domain\Stores\Enums\StoreStatus;

/*
 * Mirrors store_status_history_transition_check (data-model.md §Store status machine, FR-006).
 */

describe('FR-006 store status machine', function () {
    it('allows exactly the transitions of data-model.md', function (StoreStatus $from, StoreStatus $to, bool $isLegal) {
        expect($from->canTransitionTo($to))->toBe($isLegal);
    })->with(transitionMatrix(StoreStatus::class, [
        ['pending', 'active'],
        ['pending', 'rejected'],
        ['rejected', 'pending'],
        ['active', 'suspended'],
        ['suspended', 'active'],
    ]));
});
