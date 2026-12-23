<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

/*
 * `POST /api/admin/stores/{id}/suspend` and `/reactivate` (US-STORE-04, FR-008): the store stops
 * selling at once, its unpaid orders end and paid ones stay. How one order ends is covered by
 * ExpireSuspendedStoreOrderTest.
 */

describe('US6 AC4 suspending a store', function () {
    it('records the admin and the reason, answers with the store details and sends no email', function () {
        Mail::fake();
        Notification::fake();
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->sellable()->create();

        $suspended = $this->actingAs($admin)
            ->postJson("/api/admin/stores/{$store->id}/suspend", ['reason' => 'Counterfeit goods'])
            ->assertOk()
            ->assertJsonPath('data.status', 'suspended')
            ->assertJsonPath('data.history.0.reason', 'Counterfeit goods')
            ->assertJsonPath('data.history.0.actor', ['kind' => 'admin', 'name' => $admin->name]);

        expect($suspended->json('data'))->toEqual($this->getJson("/api/admin/stores/{$store->id}")->json('data'));
        Mail::assertNothingOutgoing();
        Notification::assertNothingSent();
    });

    it('ends every unpaid order of the store, and only those', function () {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->sellable()->create();
        $unpaid = [reservedOrder(['store_id' => $store->id]), reservedOrder(['store_id' => $store->id])];
        $paid = Order::factory()->paid()->create(['store_id' => $store->id]);
        $otherStores = reservedOrder();
        $closedPages = recordClosedPages();

        $this->actingAs($admin)
            ->postJson("/api/admin/stores/{$store->id}/suspend", ['reason' => 'Counterfeit goods'])
            ->assertOk();

        expect($closedPages->getArrayCopy())->toEqualCanonicalizing(array_column($unpaid, 'stripe_checkout_session_id'));
        foreach ($unpaid as $order) {
            expect($order->fresh()->status)->toBe(OrderStatus::Expired)
                ->and(OrderStatusChange::query()->where('order_id', $order->id)->sole()->reason)->toBe(OrderStatusReason::StoreSuspended)
                ->and(ProductVariant::query()->find($order->items()->value('variant_id'))->reserved)->toBe(0);
        }
        expect($paid->fresh()->status)->toBe(OrderStatus::Confirmed)
            ->and($otherStores->fresh()->status)->toBe(OrderStatus::PendingPayment);
    });

    it('stops all selling and keeps the cart, until the store is reactivated', function () {
        Mail::fake();
        $admin = User::factory()->platformAdmin()->create();
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->featured()->create(['name' => 'Hoodie']);
        $variant = ProductVariant::factory()->for($product)->withStock(5)->create();
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 1]);

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/suspend", ['reason' => 'Counterfeit goods'])->assertOk();

        $this->getJson("/api/stores/{$store->slug}")->assertNotFound()->assertJsonPath('code', 'STORE_UNAVAILABLE');
        $this->getJson('/api/search?q=hoodie')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/api/home')->assertOk()->assertJsonPath('data.featured', [])->assertJsonPath('data.stores', []);
        $this->getJson('/api/stores')->assertOk()->assertJsonPath('data', []);
        $this->actingAs($shopper)
            ->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE');
        expect($shopper->cartItems()->count())->toBe(1);

        $this->actingAs($admin)
            ->postJson("/api/admin/stores/{$store->id}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.status', 'active');

        $this->getJson("/api/stores/{$store->slug}")->assertOk();
        $this->getJson('/api/search?q=hoodie')->assertOk()->assertJsonPath('data.0.id', $product->id);
        $this->getJson('/api/home')->assertOk()->assertJsonPath('data.featured.0.id', $product->id)->assertJsonPath('data.stores.0.id', $store->id);
        $this->getJson('/api/stores')->assertOk()->assertJsonPath('data.0.id', $store->id);
        $this->actingAs($shopper)->getJson("/api/checkout/{$store->slug}/quote")->assertOk();
        Mail::assertNothingOutgoing();
    });

    it('returns 422 without a reason of at most 1000 characters and leaves the store selling', function (array $payload) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->sellable()->create();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/suspend", $payload)
            ->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors('reason');

        expect($store->fresh()->canSell())->toBeTrue()
            ->and(StoreStatusChange::query()->count())->toBe(0);
    })->with([
        'no reason' => [[]],
        'a blank reason' => [['reason' => '   ']],
        'a reason that is not text' => [['reason' => ['Counterfeit goods']]],
        '1001 characters' => [['reason' => str_repeat('x', 1001)]],
    ]);
});

describe('FR-006 who can be suspended or reactivated, and by whom', function () {
    it('returns 409 ILLEGAL_TRANSITION and changes nothing', function (string $action, string $state) {
        $admin = User::factory()->platformAdmin()->create();
        $store = Store::factory()->{$state}()->create();
        $original = $store->fresh()->getAttributes();

        $this->actingAs($admin)->postJson("/api/admin/stores/{$store->id}/{$action}", [
            'reason' => 'Counterfeit goods',
            'updated_at' => $store->updated_at->toIso8601String(),
        ])
            ->assertConflict()
            ->assertJsonPath('code', 'ILLEGAL_TRANSITION');

        expect($store->fresh()->getAttributes())->toBe($original)
            ->and(StoreStatusChange::query()->count())->toBe(0);
    })->with([
        'suspending a waiting store' => ['suspend', 'pending'],
        'suspending a rejected store' => ['suspend', 'rejected'],
        'suspending a suspended store' => ['suspend', 'suspended'],
        'reactivating a waiting store' => ['reactivate', 'pending'],
        'reactivating a rejected store' => ['reactivate', 'rejected'],
        'reactivating an active store' => ['reactivate', 'active'],
        'approving a suspended store' => ['approve', 'suspended'],
    ]);

    it('returns 403 and changes nothing', function (string $action, string $state, Closure $user, string $code) {
        $store = Store::factory()->{$state}()->create();
        $original = $store->fresh()->getAttributes();

        $this->actingAs($user())->postJson("/api/admin/stores/{$store->id}/{$action}", ['reason' => 'Counterfeit goods'])
            ->assertForbidden()
            ->assertJsonPath('code', $code);

        expect($store->fresh()->getAttributes())->toBe($original);
    })->with([
        'suspend' => ['suspend', 'sellable'],
        'reactivate' => ['reactivate', 'suspended'],
    ])->with([
        'the demo admin' => [fn () => User::factory()->platformAdmin()->demo(DemoRole::Admin)->create(), 'DEMO_READ_ONLY'],
        'not an admin' => [fn () => User::factory()->create(), 'FORBIDDEN'],
    ]);
});
