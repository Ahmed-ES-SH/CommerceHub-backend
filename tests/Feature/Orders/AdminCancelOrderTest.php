<?php

use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Jobs\RefundOrder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * `POST /api/admin/orders/{number}/cancel` (US-ORD-03). What cancelling does is covered by
 * CancelPaidOrderTest; these cover what the endpoint adds.
 */

beforeEach(function () {
    Queue::fake([RefundOrder::class]);
});

function cancelAsAdmin(Order $order, ?User $admin = null): TestResponse
{
    return test()->actingAs($admin ?? User::factory()->platformAdmin()->create())
        ->postJson("/api/admin/orders/{$order->number}/cancel");
}

describe('US-ORD-03 an admin cancels a paid order', function () {
    it('cancels as that admin and answers the order as it is then', function () {
        $admin = User::factory()->platformAdmin()->create(['name' => 'Nadia Fawzy']);
        $order = paidOrder();

        cancelAsAdmin($order, $admin)
            ->assertOk()
            ->assertJsonPath('data.number', $order->number)
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.payment_status', 'refund_pending')
            ->assertJsonPath('data.history.2.reason', 'ADMIN_CANCELLED')
            ->assertJsonPath('data.history.2.actor_name', 'Nadia Fawzy')
            ->assertJsonPath('data.reversed_share_cents', 12400);

        expect(OrderStatusChange::query()->where('reason', OrderStatusReason::AdminCancelled)->pluck('actor_id')->all())
            ->toBe([$admin->id, $admin->id]);
        Queue::assertPushed(RefundOrder::class, 1);
    });

    it('answers 200 and changes nothing when an admin asks again', function () {
        $order = paidOrder();
        cancelAsAdmin($order)->assertOk();
        $rows = OrderStatusChange::query()->count();

        cancelAsAdmin($order)->assertOk()->assertJsonPath('data.status', 'cancelled');

        expect(OrderStatusChange::query()->count())->toBe($rows);
        Queue::assertPushed(RefundOrder::class, 1);
    });

    it('returns 409 after the shopper has cancelled', function () {
        $order = paidOrder();
        app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $order->user_id);

        cancelAsAdmin($order)->assertConflict()->assertJsonPath('code', 'ORDER_NOT_CANCELLABLE');

        expect(OrderStatusChange::query()->where('reason', OrderStatusReason::AdminCancelled)->exists())->toBeFalse();
    });

    it('cancels an order of a suspended store', function () {
        $order = paidOrder();
        suspendStore($order->store);

        cancelAsAdmin($order)->assertOk()->assertJsonPath('data.status', 'cancelled');
    });

    it('returns 404 for a number no order has', function () {
        $this->actingAs(User::factory()->platformAdmin()->create())
            ->postJson('/api/admin/orders/CH-999999/cancel')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('cancelling through the admin is for real platform admins', function () {
    it('returns 401 to a guest', function () {
        $order = paidOrder();

        $this->postJson("/api/admin/orders/{$order->number}/cancel")
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
    });

    it('returns 403 to the order\'s own shopper and seller', function (Closure $userOf) {
        $order = paidOrder();

        cancelAsAdmin($order, $userOf($order))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
    })->with([
        'its shopper' => [fn (Order $order) => $order->user],
        'its seller' => [fn (Order $order) => $order->store->owner],
    ]);

    it('returns 403 to the demo admin and changes nothing', function () {
        $order = paidOrder();

        cancelAsAdmin($order, User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect($order->fresh()->status)->toBe(OrderStatus::Confirmed);
        Queue::assertNotPushed(RefundOrder::class);
    });

    it('returns 403 to the demo admin before looking up the order', function () {
        $this->actingAs(User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->postJson('/api/admin/orders/CH-999999/cancel')
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');
    });
});
