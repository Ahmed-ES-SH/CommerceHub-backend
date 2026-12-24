<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/*
 * The shopper's and the seller's cancel of a paid order (US-ORD-03). What a cancellation does to the
 * money and the stock is tested on CancelPaidOrder.
 */

function cancelAsShopper(Order $order): TestResponse
{
    Sanctum::actingAs($order->user);

    return test()->postJson("/api/orders/{$order->number}/cancel");
}

function cancelAsSeller(Order $order): TestResponse
{
    Sanctum::actingAs($order->store->owner);

    return test()->postJson("/api/vendor/orders/{$order->number}/cancel");
}

/**
 * Who the history says cancelled the order, and why.
 *
 * @return list<array{string, ?int, string}>
 */
function cancellationEntries(Order $order): array
{
    return OrderStatusChange::query()->where('order_id', $order->id)->whereNotNull('reason')->orderBy('id')->get()
        ->map(fn (OrderStatusChange $change) => [$change->to_value, $change->actor_id, $change->reason->value])
        ->all();
}

beforeEach(function () {
    Queue::fake([RefundOrder::class, RevalidateStorefront::class]);
});

describe('cancelling an order', function () {
    it('cancels as the shopper and answers the order as the shopper sees it', function () {
        $order = paidOrder();

        $response = cancelAsShopper($order);

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refund_pending')
            ->assertJsonMissingPath('data.vendor_share_cents');
        expect(cancellationEntries($order))->toBe([
            ['cancelled', $order->user_id, 'CUSTOMER_CANCELLED'],
            ['refund_pending', $order->user_id, 'CUSTOMER_CANCELLED'],
        ]);
        $response->assertExactJson($this->getJson("/api/orders/{$order->number}")->json());
        Queue::assertPushed(RefundOrder::class, 1);
    });

    it('cancels as the seller and answers the order as the seller sees it', function () {
        $order = paidOrder();
        $sellerId = $order->store->owner_id;

        $response = cancelAsSeller($order);

        $response->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refund_pending')
            ->assertJsonPath('data.reversed_share_cents', 12400);
        expect(cancellationEntries($order))->toBe([
            ['cancelled', $sellerId, 'VENDOR_CANCELLED'],
            ['refund_pending', $sellerId, 'VENDOR_CANCELLED'],
        ]);
        $response->assertExactJson($this->getJson("/api/vendor/orders/{$order->number}")->json());
        Queue::assertPushed(RefundOrder::class, 1);
    });

    it('answers 200 again to the side that cancelled and queues no second refund', function (Closure $cancel) {
        $order = paidOrder();
        $cancel($order)->assertOk();

        $cancel($order)->assertOk()->assertJsonPath('data.status', 'cancelled');

        expect(cancellationEntries($order))->toHaveCount(2);
        Queue::assertPushed(RefundOrder::class, 1);
    })->with([
        'the shopper' => [fn (Order $order) => cancelAsShopper($order)],
        'the seller' => [fn (Order $order) => cancelAsSeller($order)],
    ]);

    it('returns 409 ORDER_NOT_CANCELLABLE after the other side cancelled', function (Closure $first, Closure $second) {
        $order = paidOrder();
        $first($order)->assertOk();

        $second($order)->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');

        expect(cancellationEntries($order))->toHaveCount(2);
    })->with([
        'the seller after the shopper' => [fn (Order $order) => cancelAsShopper($order), fn (Order $order) => cancelAsSeller($order)],
        'the shopper after the seller' => [fn (Order $order) => cancelAsSeller($order), fn (Order $order) => cancelAsShopper($order)],
    ]);

    it('returns 409 ORDER_NOT_CANCELLABLE once the delivery has started', function (Closure $cancel) {
        $order = advanceDelivery(paidOrder(), FulfillmentStatus::Processing);

        $cancel($order)->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
        Queue::assertNotPushed(RefundOrder::class);
    })->with([
        'the shopper' => [fn (Order $order) => cancelAsShopper($order)],
        'the seller' => [fn (Order $order) => cancelAsSeller($order)],
    ]);

    // The seller's refusal is with the other changes of a suspended store, in SuspendedVendorTest.
    it('still lets the shopper cancel an order of a suspended store', function () {
        $order = paidOrder();
        suspendStore($order->store);

        cancelAsShopper($order)->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('lets the demo seller cancel while the customer stays hidden', function () {
        $order = paidOrder();
        $order->user->update(['name' => 'Omar Khaled']);
        $order->store->owner->forceFill(['is_demo' => true, 'demo_role' => DemoRole::Vendor])->save();

        cancelAsSeller($order)
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.customer_name', 'O••• K•••');
    });
});

describe('cancel access', function () {
    it('returns 404 to someone whose order it is not and changes nothing', function (Closure $actor, string $path) {
        $order = paidOrder();
        Sanctum::actingAs($actor());

        $this->postJson(str_replace('{number}', $order->number, $path))
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
    })->with([
        'another shopper' => [fn () => User::factory()->create(), '/api/orders/{number}/cancel'],
        'another store\'s seller' => [fn () => Store::factory()->sellable()->create()->owner, '/api/vendor/orders/{number}/cancel'],
    ]);

    it('returns 401 to a guest on the shopper\'s route', function () {
        $this->postJson('/api/orders/CH-000001/cancel')->assertUnauthorized();
    });
});
