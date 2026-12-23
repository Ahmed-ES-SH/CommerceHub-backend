<?php

use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\PaymentStatus;

/*
 * The application half of the order state machine (FR-029). OrderStatus must match the
 * orders_status_transition_guard trigger pair for pair (tests/Database/StatusTransitionGuardsTest).
 */

describe('FR-029 order state machine', function () {
    it('allows exactly the OrderStatus transitions of data-model.md', function (OrderStatus $from, OrderStatus $to, bool $isLegal) {
        expect($from->canTransitionTo($to))->toBe($isLegal);
    })->with(transitionMatrix(OrderStatus::class, [
        ['pending_payment', 'confirmed'],
        ['pending_payment', 'expired'],
        ['pending_payment', 'cancelled'],
        ['confirmed', 'cancelled'],
    ]));

    it('allows exactly the PaymentStatus transitions of data-model.md', function (PaymentStatus $from, PaymentStatus $to, bool $isLegal) {
        expect($from->canTransitionTo($to))->toBe($isLegal);
    })->with(transitionMatrix(PaymentStatus::class, [
        ['unpaid', 'paid'],
        ['unpaid', 'failed'],
        ['failed', 'paid'],
        ['paid', 'refund_pending'],
        ['refund_pending', 'refunded'],
        ['refund_pending', 'refund_failed'],
        ['refunded', 'refund_failed'],
    ]));

    it('allows only forward FulfillmentStatus steps', function (FulfillmentStatus $from, FulfillmentStatus $to, bool $isLegal) {
        expect($from->canTransitionTo($to))->toBe($isLegal);
    })->with(transitionMatrix(FulfillmentStatus::class, [
        ['unfulfilled', 'processing'],
        ['processing', 'shipped'],
        ['shipped', 'delivered'],
    ]));
});
