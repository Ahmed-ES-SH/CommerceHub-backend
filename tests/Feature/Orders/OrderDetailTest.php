<?php

use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;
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
        $firstPhoto = ProductImage::factory()->for($item->variant->product)->create(['sort_order' => 0]);
        OrderStatusChange::factory()->for($order)->create(['actor_type' => OrderActorType::Customer, 'actor_id' => $order->user_id]);
        Sanctum::actingAs($order->user);

        $this->getJson("/api/orders/{$order->number}")
            ->assertOk()
            ->assertExactJson(['data' => [
                'number' => $order->number,
                'store' => ['id' => $order->store_id, 'slug' => 'cedar', 'name' => 'Cedar', 'theme' => ['primary' => '#112233']],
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
                'items' => [[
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
                    ]],
                ]],
                'shipping_address' => [
                    'recipient_name' => 'Mona Adel', 'line1' => '1 Nile St', 'line2' => null, 'city' => 'Cairo',
                    'state' => null, 'postal_code' => '11511', 'country' => 'EG', 'phone' => '+20100',
                ],
                'history' => [[
                    'axis' => 'status', 'from' => null, 'to' => 'pending_payment',
                    'actor_type' => 'customer', 'reason' => null, 'at' => OrderStatusChange::query()->sole()->created_at->toIso8601String(),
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
