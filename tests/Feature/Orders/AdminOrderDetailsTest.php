<?php

use App\Domain\Alerts\Enums\AdminAlertType;
use App\Domain\Alerts\Models\AdminAlert;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/admin/orders/{number}` (US-ORD-02 AC1): one order of any store, with its history, money
 * and alerts.
 */

beforeEach(function () {
    Queue::fake([RefundOrder::class]);
});

function showAdminOrder(Order $order, ?User $viewer = null): TestResponse
{
    return test()->actingAs($viewer ?? User::factory()->platformAdmin()->create())
        ->getJson("/api/admin/orders/{$order->number}");
}

/**
 * reservedOrder() of this customer and store with a known address, then paid.
 */
function paidAdminOrder(User $customer, Store $store): Order
{
    $order = reservedOrder(['user_id' => $customer->id, 'store_id' => $store->id, 'shipping_address' => shippingAddress()]);
    deliverPaidSession($order);

    return $order->refresh();
}

/**
 * Stripe's report about the refund of a cancelled paidOrder().
 */
function reportAdminOrderRefund(Order $order, string $status, ?string $failureReason = null): void
{
    deliverStripeEvent('refund.updated', 'evt_refund_1', [
        'id' => 're_test_1',
        'object' => 'refund',
        'amount' => 12900,
        'currency' => 'usd',
        'payment_intent' => 'pi_test_1',
        'status' => $status,
        'failure_reason' => $failureReason,
        'metadata' => ['order_id' => (string) $order->id],
    ]);
}

describe('US-ORD-02 AC1 one order for the admin', function () {
    it('sends the whole order with its store, customer and money, and no Stripe id', function () {
        $this->freezeSecond();
        $owner = User::factory()->create(['name' => 'Salma Nabil']);
        $store = Store::factory()->for($owner, 'owner')->active()->create(['slug' => 'cedar', 'name' => 'Cedar Home']);
        $customer = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);
        $order = paidAdminOrder($customer, $store);
        $item = $order->items()->sole();
        [$confirmed, $paid] = $order->statusChanges()->orderBy('id')->get()->all();
        $now = now()->toIso8601String();
        $cause = [
            'actor_type' => 'stripe',
            'reason' => null,
            'at' => $now,
            'actor_name' => null,
            'payment_event' => ['type' => 'checkout.session.completed', 'amount_cents' => 12900, 'occurred_at' => $now],
        ];

        $response = showAdminOrder($order)->assertOk();

        expect($response->json('data'))->toEqual([
            'number' => $order->number,
            'created_at' => $now,
            'status' => 'confirmed',
            'payment_status' => 'paid',
            'fulfillment_status' => 'unfulfilled',
            'subtotal_cents' => 10000,
            'discount_cents' => 0,
            'shipping_cents' => 1500,
            'tax_cents' => 1400,
            'grand_total_cents' => 12900,
            'coupon_code' => null,
            'paid_at' => $now,
            'refunded_at' => null,
            'shipped_at' => null,
            'delivered_at' => null,
            'items' => [[
                'product_id' => $item->variant->product_id,
                'variant_id' => $item->variant_id,
                'product_name' => $item->product_name,
                'product_slug' => $item->variant->product->slug,
                'variant_label' => '',
                'sku' => $item->sku,
                'unit_price_cents' => 2500,
                'quantity' => 2,
                'line_total_cents' => 5000,
                'image' => null,
            ]],
            'shipping_address' => [
                'recipient_name' => 'Mona Adel',
                'line1' => '1 Nile St',
                'line2' => null,
                'city' => 'Cairo',
                'state' => null,
                'postal_code' => '11511',
                'country' => 'EG',
                'phone' => null,
            ],
            'history' => [
                ['id' => $confirmed->id, 'save_id' => $confirmed->id, 'axis' => 'status', 'from' => 'pending_payment', 'to' => 'confirmed', ...$cause],
                ['id' => $paid->id, 'save_id' => $confirmed->id, 'axis' => 'payment_status', 'from' => 'unpaid', 'to' => 'paid', ...$cause],
            ],
            'store' => [
                'id' => $store->id,
                'slug' => 'cedar',
                'name' => 'Cedar Home',
                'theme' => [],
                'logo' => null,
                'initials' => 'CH',
                'status' => 'active',
                'owner_name' => 'Salma Nabil',
            ],
            'customer' => ['id' => $customer->id, 'name' => 'Omar Khaled', 'email' => 'omar@example.com', 'is_hidden' => false],
            'expired_at' => null,
            'cancelled_at' => null,
            'platform_fee_cents' => 500,
            'fee_base_cents' => 10000,
            'vendor_share_cents' => 12400,
            'available_at' => now()->addDays(7)->toIso8601String(),
            'reversed_share_cents' => null,
            'reversed_at' => null,
            'restocked_at' => null,
            'paid_amount_cents' => 12900,
            'refund_failure_reason' => null,
            'alerts' => [],
        ])->and($response->getContent())
            ->not->toContain($order->stripe_checkout_session_id)
            ->not->toContain('pi_test_1')
            ->not->toContain('evt_paid_1');
    });

    it('shows the order of a suspended store', function () {
        $order = paidOrder();
        suspendStore($order->store);

        showAdminOrder($order)->assertOk()->assertJsonPath('data.store.status', 'suspended');
    });

    it('returns 404 for a number no order has', function () {
        $this->actingAs(User::factory()->platformAdmin()->create())
            ->getJson('/api/admin/orders/CH-999999')
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });
});

describe('the history of an order for the admin', function () {
    it('names who made each change, groups the changes of one save and shows the event behind them', function () {
        $this->freezeSecond();
        $admin = User::factory()->platformAdmin()->create(['name' => 'Nadia Fawzy']);
        $order = paidOrder();
        app(CancelPaidOrder::class)->handle($order, OrderActorType::Admin, $admin->id);
        reportAdminOrderRefund($order, 'succeeded');
        $now = now()->toIso8601String();

        $response = showAdminOrder($order, $admin)
            ->assertOk()
            ->assertJsonPath('data.history.*.actor_type', ['stripe', 'stripe', 'admin', 'admin', 'stripe'])
            ->assertJsonPath('data.history.*.actor_name', [null, null, 'Nadia Fawzy', 'Nadia Fawzy', null])
            ->assertJsonPath('data.history.2.reason', 'ADMIN_CANCELLED')
            ->assertJsonPath('data.history.2.payment_event', null)
            ->assertJsonPath('data.history.4.payment_event', ['type' => 'refund.updated', 'amount_cents' => 12900, 'occurred_at' => $now])
            ->assertJsonPath('data.cancelled_at', $now)
            ->assertJsonPath('data.refunded_at', $now)
            ->assertJsonPath('data.reversed_share_cents', 12400)
            ->assertJsonPath('data.restocked_at', $now);

        $ids = $response->json('data.history.*.id');
        expect($response->json('data.history.*.save_id'))->toBe([$ids[0], $ids[0], $ids[2], $ids[2], $ids[4]]);
    });

    it('names the seller who moved the delivery on', function () {
        $order = advanceDelivery(paidOrder(), FulfillmentStatus::Processing);

        showAdminOrder($order)
            ->assertOk()
            ->assertJsonPath('data.history.2.actor_type', 'vendor')
            ->assertJsonPath('data.history.2.actor_name', $order->store->owner->name);
    });

    it('sends no name for an account that no longer exists', function () {
        $admin = User::factory()->platformAdmin()->create();
        $order = paidOrder();
        app(CancelPaidOrder::class)->handle($order, OrderActorType::Admin, $admin->id);
        AdminAlert::factory()->create(['order_id' => $order->id, 'resolved_at' => now(), 'resolved_by' => $admin->id]);
        $admin->delete();

        showAdminOrder($order)
            ->assertOk()
            ->assertJsonPath('data.history.2.actor_type', 'admin')
            ->assertJsonPath('data.history.2.actor_name', null)
            ->assertJsonPath('data.alerts.0.resolved_by', null);
    });
});

describe('the money of an order for the admin', function () {
    it('sends no amount for an order that was never paid, nor for an event without one', function () {
        $order = reservedOrder();
        deliverSessionEvent($order, 'checkout.session.expired');

        showAdminOrder($order)
            ->assertOk()
            ->assertJsonPath('data.status', 'expired')
            ->assertJsonPath('data.paid_amount_cents', null)
            ->assertJsonPath('data.history.0.payment_event.type', 'checkout.session.expired')
            ->assertJsonPath('data.history.0.payment_event.amount_cents', null);
    });

    it('sends what was paid, not the total, when the amount was wrong', function () {
        $order = reservedOrder();
        deliverPaidSession($order, sessionChanges: ['amount_total' => 100]);

        showAdminOrder($order)
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled')
            ->assertJsonPath('data.grand_total_cents', 12900)
            ->assertJsonPath('data.paid_amount_cents', 100)
            ->assertJsonPath('data.alerts.*.type', ['auto_refund_amount_mismatch']);
    });

    it('says why a refund failed, also when Stripe gave no reason', function (?string $given, string $sent) {
        $order = paidOrder();
        app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $order->user_id);
        reportAdminOrderRefund($order, 'failed', $given);

        showAdminOrder($order)
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'refund_failed')
            ->assertJsonPath('data.refund_failure_reason', $sent)
            ->assertJsonPath('data.alerts.*.type', ['refund_failed']);
    })->with([
        'with a Stripe reason' => ['declined', 'declined'],
        'without one' => [null, 'failed'],
    ]);

    it('shows an open alert and no reason while the refund request keeps failing', function () {
        $order = paidOrder();
        app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $order->user_id);
        Queue::pushed(RefundOrder::class)->sole()->failed();

        $response = showAdminOrder($order)
            ->assertOk()
            ->assertJsonPath('data.payment_status', 'refund_pending')
            ->assertJsonPath('data.refund_failure_reason', null)
            ->assertJsonPath('data.alerts.*.type', ['refund_failed'])
            ->assertJsonPath('data.alerts.0.resolved_at', null);

        // The alert's message stays on the server.
        expect($response->getContent())->not->toContain('keeps failing');
    });
});

describe('the alerts of an order for the admin', function () {
    it('lists every alert of the order, open and resolved, oldest first', function () {
        $this->freezeSecond();
        $order = paidOrder();
        $admin = User::factory()->platformAdmin()->create(['name' => 'Nadia Fawzy']);
        $ofOrder = ['order_id' => $order->id, 'store_id' => $order->store_id];
        $open = AdminAlert::factory()->create([...$ofOrder, 'type' => AdminAlertType::RefundFailed]);
        $resolved = AdminAlert::factory()->create([
            ...$ofOrder,
            'type' => AdminAlertType::AutoRefundAmountMismatch,
            'created_at' => now()->subDay(),
            'resolved_at' => now(),
            'resolved_by' => $admin->id,
            'resolution_note' => 'Repaid by bank transfer.',
        ]);
        AdminAlert::factory()->create(['type' => AdminAlertType::RefundFailed, 'order_id' => Order::factory()]);
        $shared = ['order' => ['number' => $order->number], 'store' => ['id' => $order->store_id, 'name' => $order->store->name]];

        $response = showAdminOrder($order)->assertOk();

        expect($response->json('data.alerts'))->toEqual([
            [
                'id' => $resolved->id,
                'type' => 'auto_refund_amount_mismatch',
                ...$shared,
                'created_at' => now()->subDay()->toIso8601String(),
                'resolved_at' => now()->toIso8601String(),
                'resolved_by' => 'Nadia Fawzy',
                'resolution_note' => 'Repaid by bank transfer.',
            ],
            [
                'id' => $open->id,
                'type' => 'refund_failed',
                ...$shared,
                'created_at' => now()->toIso8601String(),
                'resolved_at' => null,
                'resolved_by' => null,
                'resolution_note' => null,
            ],
        ]);
    });
});

describe('US-DEMO-02 AC1 FR-049 the demo admin reads an order', function () {
    it('sees every real person on it hidden and no note', function () {
        $owner = User::factory()->create(['name' => 'Salma Nabil']);
        $store = Store::factory()->for($owner, 'owner')->active()->create(['name' => 'Cedar']);
        $customer = User::factory()->create(['name' => 'Omar Khaled', 'email' => 'omar@example.com']);
        $order = paidAdminOrder($customer, $store);
        app(CancelPaidOrder::class)->handle($order, OrderActorType::Customer, $customer->id);
        AdminAlert::factory()->create([
            'order_id' => $order->id,
            'resolved_at' => now(),
            'resolved_by' => User::factory()->platformAdmin()->create(['name' => 'Nadia Fawzy'])->id,
            'resolution_note' => 'Called Omar.',
        ]);

        $response = showAdminOrder($order, User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('data.customer', ['id' => $customer->id, 'name' => 'O••• K•••', 'email' => 'o•••@•••', 'is_hidden' => true])
            ->assertJsonPath('data.shipping_address.recipient_name', 'M••• A•••')
            ->assertJsonPath('data.shipping_address.line1', null)
            ->assertJsonPath('data.store.owner_name', 'S••• N•••')
            ->assertJsonPath('data.history.2.actor_name', 'O••• K•••')
            ->assertJsonPath('data.alerts.0.resolved_by', 'N••• F•••')
            ->assertJsonPath('data.alerts.0.resolution_note', null);

        expect($response->getContent())
            ->not->toContain('Omar')
            ->not->toContain('Nabil')
            ->not->toContain('Fawzy')
            ->not->toContain('1 Nile St');
    });

    it('sees the sample people in full, but still no note', function () {
        $customer = User::factory()->demo()->create(['name' => 'Salma Nabil']);
        $order = paidAdminOrder($customer, Store::factory()->active()->create());
        AdminAlert::factory()->create([
            'order_id' => $order->id,
            'resolved_at' => now(),
            'resolved_by' => User::factory()->platformAdmin()->demo()->create(['name' => 'Karim Samir'])->id,
            'resolution_note' => 'Sample note.',
        ]);

        showAdminOrder($order, User::factory()->platformAdmin()->demo(DemoRole::Admin)->create())
            ->assertOk()
            ->assertJsonPath('data.customer.name', 'Salma Nabil')
            ->assertJsonPath('data.customer.is_hidden', false)
            ->assertJsonPath('data.alerts.0.resolved_by', 'Karim Samir')
            ->assertJsonPath('data.alerts.0.resolution_note', null);
    });
});

describe('admin order queries', function () {
    it('runs as many queries for four lines, changes and alerts as for one', function () {
        $admin = User::factory()->platformAdmin()->create();
        $countQueries = function (int $size) use ($admin): int {
            $order = Order::factory()->paid()->create();

            foreach (range(1, $size) as $ignored) {
                $item = OrderItem::factory()->for($order)->create();
                ProductImage::factory()->for($item->variant->product)->create();
                OrderStatusChange::factory()->for($order)->create([
                    'actor_type' => OrderActorType::Admin,
                    'actor_id' => User::factory(),
                    'payment_event_id' => PaymentEvent::factory(),
                ]);
                AdminAlert::factory()->create(['order_id' => $order->id, 'resolved_at' => now(), 'resolved_by' => User::factory()]);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            showAdminOrder($order, $admin)->assertOk()->assertJsonCount($size, 'data.alerts');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        expect($countQueries(4))->toBe($countQueries(1));
    });
});

describe('an admin order is for platform admins', function () {
    it('returns 401 to a guest', function () {
        $order = paidOrder();

        $this->getJson("/api/admin/orders/{$order->number}")
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('returns 403 to the order\'s own shopper and seller', function (Closure $userOf) {
        $order = paidOrder();

        showAdminOrder($order, $userOf($order))->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    })->with([
        'its shopper' => [fn (Order $order) => $order->user],
        'its seller' => [fn (Order $order) => $order->store->owner],
    ]);
});
