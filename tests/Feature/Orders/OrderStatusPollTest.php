<?php

use App\Domain\Orders\Models\Order;
use Laravel\Sanctum\Sanctum;

/*
 * `GET /api/orders/{number}/status` (US-CHK-03 AC1): the return page polls it. Returning from the
 * payment page proves nothing, so reading never changes the order.
 */

describe('US1 AC8 order status poll', function () {
    it('returns the three statuses and leaves the order as it was', function () {
        $order = Order::factory()->pendingPayment()->create(['stripe_checkout_session_id' => 'cs_test_1']);
        $before = $order->fresh()->getAttributes();
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}/status")
            ->assertOk()
            ->assertExactJson(['data' => [
                'number' => $order->number,
                'status' => 'pending_payment',
                'payment_status' => 'unpaid',
                'fulfillment_status' => 'unfulfilled',
            ]]);

        expect($order->fresh()->getAttributes())->toBe($before);
    });

    it('returns 404 for another shopper\'s order', function () {
        $othersOrder = Order::factory()->create();
        Sanctum::actingAs(Order::factory()->create()->user);

        $this->getJson("/api/orders/{$othersOrder->number}/status")
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('returns 401 without a token', function () {
        $this->getJson('/api/orders/CH-000001/status')->assertUnauthorized();
    });
});
