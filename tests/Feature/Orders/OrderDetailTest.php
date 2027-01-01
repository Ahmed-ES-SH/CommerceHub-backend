<?php

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Actions\TransitionOrder;
use App\Domain\Orders\Data\OrderTransition;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;

/*
 * `GET /api/orders/{number}` (US-ORD-04): everything the payment result page shows about the
 * shopper's own order.
 */

function demoLogin(DemoRole $role): User
{
    $user = User::factory()->create();
    $user->forceFill(['is_demo' => true, 'demo_role' => $role])->save();

    return $user;
}

describe('US-ORD-04 order details', function () {
    it('returns the order with its store, items, totals, address and history', function () {
        $this->freezeSecond();
        config(['commerce.image.disk' => 'public', 'filesystems.disks.public.url' => 'https://img.test']);
        $order = Order::factory()
            ->for(Store::factory()->sellable()->state(['slug' => 'cedar', 'name' => 'Cedar', 'theme' => ['primary' => '#112233']]))
            ->create([
                'shipping_address' => ['recipient_name' => 'Mona Adel', 'line1' => '1 Nile St', 'city' => 'Cairo', 'postal_code' => '11511', 'country' => 'EG', 'phone' => '+20100'],
                'stripe_checkout_session_id' => 'cs_test_1',
                'checkout_url' => 'https://checkout.stripe.test/cs_test_1',
            ]);
        $item = OrderItem::factory()->for($order)->create([
            'product_name' => 'Hoodie', 'variant_label' => 'M', 'sku' => 'HOOD-M', 'unit_price_cents' => 5000, 'quantity' => 2,
        ]);
        ProductImage::factory()->for($item->variant->product)->create(['sort_order' => 1]);
        $firstPhoto = ProductImage::factory()->for($item->variant->product)->create(['sort_order' => 0, 'alt_text' => 'A grey hoodie']);
        $placed = OrderStatusChange::factory()->for($order)->create(['actor_type' => OrderActorType::Customer, 'actor_id' => $order->user_id]);
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}")
            ->assertOk()
            ->assertExactJson(['data' => [
                'number' => $order->number,
                'store' => [
                    'id' => $order->store_id, 'slug' => 'cedar', 'name' => 'Cedar', 'theme' => ['primary' => '#112233'],
                    'logo' => null, 'is_available' => true,
                ],
                'created_at' => now()->toIso8601String(),
                'status' => 'pending_payment',
                'payment_status' => 'unpaid',
                'fulfillment_status' => 'unfulfilled',
                'subtotal_cents' => 10000,
                'discount_cents' => 0,
                'shipping_cents' => 1500,
                'tax_cents' => 1400,
                'grand_total_cents' => 12900,
                'coupon_code' => null,
                'paid_at' => null,
                'refunded_at' => null,
                'shipped_at' => null,
                'delivered_at' => null,
                'items' => [[
                    'product_id' => $item->variant->product_id,
                    'variant_id' => $item->variant_id,
                    'product_name' => 'Hoodie',
                    'product_slug' => $item->variant->product->slug,
                    'variant_label' => 'M',
                    'sku' => 'HOOD-M',
                    'unit_price_cents' => 5000,
                    'quantity' => 2,
                    'line_total_cents' => 10000,
                    'image' => ['urls' => [
                        '400' => "https://img.test/{$firstPhoto->object_key}_400.webp",
                        '800' => "https://img.test/{$firstPhoto->object_key}_800.webp",
                        '1600' => "https://img.test/{$firstPhoto->object_key}_1600.webp",
                    ], 'alt_text' => 'A grey hoodie'],
                ]],
                'shipping_address' => [
                    'recipient_name' => 'Mona Adel', 'line1' => '1 Nile St', 'line2' => null, 'city' => 'Cairo',
                    'state' => null, 'postal_code' => '11511', 'country' => 'EG', 'phone' => '+20100',
                ],
                'history' => [[
                    'id' => $placed->id, 'save_id' => $placed->id, 'axis' => 'status', 'from' => null, 'to' => 'pending_payment',
                    'actor_type' => 'customer', 'reason' => null, 'at' => $placed->refresh()->created_at->toIso8601String(),
                ]],
                'reserved_until' => now()->addMinutes(31)->toIso8601String(),
                'checkout_url' => 'https://checkout.stripe.test/cs_test_1',
            ]]);
    });

    it('sends a null image for a product without a photo', function () {
        $order = Order::factory()->create();
        OrderItem::factory()->for($order)->create();
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}")->assertOk()->assertJsonPath('data.items.0.image', null);
    });

    it('sends the payment page only while the order can still be paid', function (Closure $makeOrder, ?string $expected) {
        $this->freezeSecond();
        $order = $makeOrder();
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}")->assertOk()->assertJsonPath('data.checkout_url', $expected);
    })->with([
        'one second left' => [fn () => Order::factory()->create(['checkout_url' => 'https://pay.test', 'reserved_until' => now()->addSecond()]), 'https://pay.test'],
        'time just ended' => [fn () => Order::factory()->create(['checkout_url' => 'https://pay.test', 'reserved_until' => now()]), null],
        'already paid' => [fn () => Order::factory()->paid()->create(['checkout_url' => 'https://pay.test']), null],
        'abandoned with time left' => [fn () => Order::factory()->expired()->create(['checkout_url' => 'https://pay.test']), null],
    ]);

    it('sends when the order was paid, refunded, shipped and delivered', function () {
        $order = Order::factory()->paid()->create([
            'paid_at' => '2026-03-01 10:00:00',
            'refunded_at' => '2026-03-02 11:00:00',
            'shipped_at' => '2026-03-03 12:00:00',
            'delivered_at' => '2026-03-04 13:00:00',
        ]);
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}")
            ->assertOk()
            ->assertJsonPath('data.paid_at', '2026-03-01T10:00:00+00:00')
            ->assertJsonPath('data.refunded_at', '2026-03-02T11:00:00+00:00')
            ->assertJsonPath('data.shipped_at', '2026-03-03T12:00:00+00:00')
            ->assertJsonPath('data.delivered_at', '2026-03-04T13:00:00+00:00');
    });

    it('says only that the store is unavailable when it is suspended', function () {
        $order = Order::factory()
            ->for(Store::factory()->suspended()->state(['slug' => 'cedar', 'name' => 'Cedar', 'theme' => ['primary' => '#112233']]))
            ->create();
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}")
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json->where('data.store', [
                'id' => $order->store_id, 'slug' => 'cedar', 'name' => 'Cedar', 'theme' => ['primary' => '#112233'],
                'logo' => null, 'is_available' => false,
            ])->etc());
    });

    it('runs the same number of queries for one item and for four', function () {
        $queriesFor = function (int $itemCount): int {
            $order = Order::factory()->create();
            OrderItem::factory()->count($itemCount)->for($order)->create()
                ->each(fn (OrderItem $item) => ProductImage::factory()->for($item->variant->product)->create());
            Sanctum::actingAs($order->user);
            DB::flushQueryLog();
            DB::enableQueryLog();

            $this->getJson("/api/orders/{$order->number}")->assertOk()->assertJsonCount($itemCount, 'data.items');
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };

        expect($queriesFor(4))->toBe($queriesFor(1));
    });
});

describe('history entries of one change', function () {
    it('gives the entries of a payment and of a cancellation the lowest id among them as save_id', function () {
        $order = paidOrder();
        app(TransitionOrder::class)->handle($order, new OrderTransition(
            status: OrderStatus::Cancelled,
            paymentStatus: PaymentStatus::RefundPending,
            actorType: OrderActorType::Customer,
            actorId: $order->user_id,
            reason: OrderStatusReason::CustomerCancelled,
        ));
        Sanctum::actingAs($order->user);

        $history = $this->getJson("/api/orders/{$order->number}")->assertOk()->json('data.history');

        [$confirmed, , $cancelled] = array_column($history, 'id');
        expect(array_column($history, 'save_id'))->toBe([$confirmed, $confirmed, $cancelled, $cancelled]);
    });

    it('keeps two delivery steps made in the same second apart', function () {
        $this->freezeSecond();
        $order = Order::factory()->paid()->create();

        foreach ([FulfillmentStatus::Processing, FulfillmentStatus::Shipped] as $step) {
            app(TransitionOrder::class)->handle($order, new OrderTransition(
                fulfillmentStatus: $step,
                actorType: OrderActorType::Vendor,
                actorId: $order->store->owner_id,
            ));
        }
        Sanctum::actingAs($order->user);

        $history = $this->getJson("/api/orders/{$order->number}")->assertOk()->json('data.history');

        expect($history)->toHaveCount(2)
            ->and(array_column($history, 'save_id'))->toBe(array_column($history, 'id'));
    });

    it('takes changes without a cause for one save when the actor and the time are the same', function (
        array $paidChange,
        bool $isOneSave,
    ) {
        $this->freezeSecond();
        $order = Order::factory()->paid()->create();
        $confirmed = OrderStatusChange::factory()->for($order)->create([
            'axis' => 'status', 'from_value' => 'pending_payment', 'to_value' => 'confirmed',
            'actor_type' => 'stripe', 'created_at' => now(),
        ]);
        $paid = OrderStatusChange::factory()->for($order)->create([
            'axis' => 'payment_status', 'from_value' => 'unpaid', 'to_value' => 'paid',
            'actor_type' => 'stripe', 'created_at' => now(), ...$paidChange,
        ]);
        Sanctum::actingAs($order->user);

        $history = $this->getJson("/api/orders/{$order->number}")->assertOk()->json('data.history');

        expect(array_column($history, 'save_id'))->toBe([$confirmed->id, $isOneSave ? $confirmed->id : $paid->id]);
    })->with([
        'the same actor at the same time, as in a sample order' => [[], true],
        'another actor at the same time' => [['actor_type' => 'system'], false],
        'the same actor a second later' => [fn () => ['created_at' => now()->addSecond()], false],
    ]);

    it('groups older entries of different times by their actor and cause', function () {
        $order = Order::factory()->paid()->create();
        [$paid, $refunded, $failed] = PaymentEvent::factory()->count(3)->create()->modelKeys();
        $ids = collect([
            ['status', 'pending_payment', 'confirmed', 'stripe', null, $paid],
            ['payment_status', 'unpaid', 'paid', 'stripe', null, $paid],
            ['status', 'confirmed', 'cancelled', 'admin', 'ADMIN_CANCELLED', null],
            ['payment_status', 'paid', 'refund_pending', 'admin', 'ADMIN_CANCELLED', null],
            ['payment_status', 'refund_pending', 'refunded', 'stripe', null, $refunded],
            ['payment_status', 'refunded', 'refund_failed', 'stripe', null, $failed],
        ])->map(fn (array $row, int $secondsLater) => OrderStatusChange::factory()->for($order)->create([
            'axis' => $row[0], 'from_value' => $row[1], 'to_value' => $row[2], 'actor_type' => $row[3],
            'reason' => $row[4], 'payment_event_id' => $row[5], 'created_at' => now()->addSeconds($secondsLater),
        ])->id)->all();
        Sanctum::actingAs($order->user);

        $history = $this->getJson("/api/orders/{$order->number}")->assertOk()->json('data.history');

        expect(array_column($history, 'save_id'))->toBe([$ids[0], $ids[0], $ids[2], $ids[2], $ids[4], $ids[5]]);
    });
});

describe('D14 FR-049 demo logins', function () {
    it('hides who the order is shipped to from everyone who shares the login', function (DemoRole $role, string $name, string $hiddenName) {
        $order = Order::factory()->for(demoLogin($role))->create(['shipping_address' => [
            'recipient_name' => $name, 'line1' => '1 Nile St', 'line2' => 'Flat 4', 'city' => 'Cairo',
            'state' => 'Giza', 'postal_code' => '11511', 'country' => 'EG', 'phone' => '+20100',
        ]]);
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}")
            ->assertOk()
            ->assertJsonPath('data.grand_total_cents', 12900)
            ->assertJsonPath('data.shipping_address', [
                'recipient_name' => $hiddenName, 'line1' => null, 'line2' => null, 'city' => 'Cairo',
                'state' => null, 'postal_code' => null, 'country' => 'EG', 'phone' => null,
            ]);
    })->with([
        'customer' => [DemoRole::Customer, 'Omar Khaled', 'O••• K•••'],
        'customer, one short name' => [DemoRole::Customer, 'Al', 'A•••'],
        'customer, Arabic name with extra spaces' => [DemoRole::Customer, ' عمر  خالد ', 'ع••• خ•••'],
        'vendor' => [DemoRole::Vendor, 'Omar Khaled', 'O••• K•••'],
    ]);
});

describe('order details access', function () {
    it('returns 404 for another shopper\'s order', function () {
        $othersOrder = Order::factory()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->getJson("/api/orders/{$othersOrder->number}")
            ->assertNotFound()
            ->assertJsonPath('code', 'NOT_FOUND');
    });

    it('returns 401 without a token', function () {
        $this->getJson('/api/orders/CH-000001')->assertUnauthorized();
    });
});
