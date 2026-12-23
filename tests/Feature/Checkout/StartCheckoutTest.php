<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Enums\InventoryMovementType;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Enums\OrderStatusReason;
use App\Domain\Orders\Enums\PaymentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderStatusChange;
use App\Domain\Payments\Actions\CloseUnpaidOrder;
use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Exceptions\CheckoutSessionCompleted;
use App\Domain\Payments\Exceptions\PaymentProviderUnavailable;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

/*
 * `POST /api/checkout/{storeSlug}` (FR-022..FR-024, FR-034): one pending order per shopper and
 * store, stock reserved with the order, and Stripe called only outside transactions. Only
 * StripeGateway is mocked.
 */

function variantInCartOf(User $shopper, Store $store, int $stock, int $quantity, int $priceCents = 14000): ProductVariant
{
    $variant = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock($stock)->create(['price_cents' => $priceCents]);
    CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => $quantity]);

    return $variant;
}

/**
 * A Stripe double that opens cs_test_1, cs_test_2, … and records every call in order.
 */
function fakeStripeSessions(): object
{
    $calls = new class
    {
        /** @var list<CheckoutSessionRequest|ExpireSessionRequest> */
        public array $requests = [];
    };

    test()->mock(StripeGateway::class, function (MockInterface $stripe) use ($calls) {
        $stripe->shouldReceive('createCheckoutSession')->andReturnUsing(function (CheckoutSessionRequest $request) use ($calls): array {
            $calls->requests[] = $request;
            $sessionNumber = count(array_filter($calls->requests, fn (object $call): bool => $call instanceof CheckoutSessionRequest));

            return ['id' => "cs_test_{$sessionNumber}", 'url' => "https://checkout.stripe.test/cs_test_{$sessionNumber}"];
        });
        $stripe->shouldReceive('expireCheckoutSession')->andReturnUsing(function (ExpireSessionRequest $request) use ($calls): void {
            $calls->requests[] = $request;
        });
    });

    return $calls;
}

/**
 * Checks out once. The closure ends the new order while Stripe is still opening its page, cs_test_1.
 *
 * @param  Closure(Order): mixed  $endTheOrder
 */
function checkoutWhoseOrderEndsWhileThePageOpens(Closure $endTheOrder): TestResponse
{
    $shopper = User::factory()->create();
    $store = Store::factory()->sellable()->create();
    variantInCartOf($shopper, $store, stock: 5, quantity: 2);
    test()->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createCheckoutSession')->once()
        ->andReturnUsing(function () use ($endTheOrder): array {
            $endTheOrder(Order::query()->sole());

            return ['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.test/cs_test_1'];
        }));
    Sanctum::actingAs($shopper);

    return test()->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()]);
}

describe('US1 AC3 new checkout', function () {
    it('creates the order with snapshots, reserves stock and opens one payment session', function () {
        $this->freezeSecond();
        $shopper = User::factory()->unverified()->create();
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create(['name' => 'Hoodie']);
        $variant = ProductVariant::factory()->for($product)->withStock(5)->create([
            'sku' => 'HOOD-M', 'price_cents' => 14000, 'attributes' => ['size' => 'M'], 'options_signature' => 'size:m',
        ]);
        CartItem::factory()->for($shopper)->create(['variant_id' => $variant->id, 'quantity' => 2]);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);

        $response = $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()]);

        $order = Order::query()->sole();
        $response->assertCreated()->assertExactJson(['data' => [
            'order_id' => $order->id,
            'number' => $order->number,
            'checkout_url' => 'https://checkout.stripe.test/cs_test_1',
            'reserved_until' => now()->addMinutes(31)->toIso8601String(),
            'reused' => false,
        ]]);
        expect($order)
            ->user_id->toBe($shopper->id)
            ->store_id->toBe($store->id)
            ->status->toBe(OrderStatus::PendingPayment)
            ->payment_status->toBe(PaymentStatus::Unpaid)
            ->subtotal_cents->toBe(28000)
            ->shipping_cents->toBe(1500)
            ->tax_cents->toBe(3920)
            ->grand_total_cents->toBe(33420)
            ->platform_fee_cents->toBe(1400)
            ->tax_rate_bps->toBe(1400)
            ->platform_fee_bps->toBe(500)
            ->shipping_address->toEqualCanonicalizing(shippingAddress())
            ->stripe_checkout_session_id->toBe('cs_test_1');
        expect($order->items()->sole())
            ->variant_id->toBe($variant->id)
            ->product_name->toBe('Hoodie')
            ->variant_label->toBe('M')
            ->sku->toBe('HOOD-M')
            ->unit_price_cents->toBe(14000)
            ->quantity->toBe(2)
            ->line_total_cents->toBe(28000);
        expect($variant->fresh())->on_hand->toBe(5)->reserved->toBe(2);
        expect(InventoryMovement::query()->sole())
            ->type->toBe(InventoryMovementType::Reserve)
            ->order_id->toBe($order->id)
            ->actor_id->toBe($shopper->id);
        expect(OrderStatusChange::query()->sole())
            ->from_value->toBeNull()
            ->to_value->toBe('pending_payment')
            ->actor_type->toBe(OrderActorType::Customer)
            ->actor_id->toBe($shopper->id);
        expect($shopper->cartItems()->count())->toBe(1);

        expect($stripe->requests)->toHaveCount(1);
        expect($stripe->requests[0])
            ->idempotencyKey->toBe("checkout-order-{$order->id}")
            ->orderId->toBe($order->id)
            ->orderNumber->toBe($order->number)
            ->amountCents->toBe(33420)
            ->paymentMethodConfigurationId->toBe('pmc_phpunit')
            ->and($stripe->requests[0]->expiresAt->equalTo(now()->addMinutes(31)))->toBeTrue();
    });

    it('sends the shopper back from Stripe to the result page in the page\'s language', function (string $locale) {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create(['slug' => 'cedar']);
        variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);

        $number = $this->postJson('/api/checkout/cedar', ['shipping_address' => shippingAddress()], ['Accept-Language' => $locale])
            ->assertCreated()
            ->json('data.number');

        expect($stripe->requests[0])
            ->successUrl->toBe("https://shop.test/{$locale}/checkout/cedar/return?order={$number}")
            ->cancelUrl->toBe("https://shop.test/{$locale}/checkout/cedar/return?order={$number}&canceled=1");
    })->with(['en', 'ar']);

    it('SC-008 charges exactly the total of the quote for the same cart', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        variantInCartOf($shopper, $store, stock: 5, quantity: 3, priceCents: 1999);
        variantInCartOf($shopper, $store, stock: 5, quantity: 1, priceCents: 333);
        fakeStripeSessions();
        Sanctum::actingAs($shopper);

        $quotedTotal = $this->getJson("/api/checkout/{$store->slug}/quote")->json('data.totals.grand_total_cents');
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();

        expect(Order::query()->sole()->grand_total_cents)->toBe($quotedTotal);
    });

    it('FR-024 never calls Stripe inside a transaction', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 9, quantity: 1);
        // RefreshDatabase wraps the test in a transaction, so "outside" is the level seen here.
        $outsideLevel = DB::transactionLevel();
        $levels = [];
        $this->mock(StripeGateway::class, function (MockInterface $stripe) use (&$levels) {
            $stripe->shouldReceive('createCheckoutSession')->andReturnUsing(function (CheckoutSessionRequest $request) use (&$levels): array {
                $levels[] = DB::transactionLevel();

                return ['id' => "cs_{$request->orderId}", 'url' => 'https://checkout.stripe.test'];
            });
            $stripe->shouldReceive('expireCheckoutSession')->andReturnUsing(function () use (&$levels): void {
                $levels[] = DB::transactionLevel();
            });
        });
        Sanctum::actingAs($shopper);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();
        CartItem::query()->where('variant_id', $variant->id)->update(['quantity' => 2]);
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();

        expect($levels)->toBe([$outsideLevel, $outsideLevel, $outsideLevel]);
    });

    it('returns 422 for an incomplete address and creates nothing', function (array $changes, string $field) {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        Sanctum::actingAs($shopper);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => [...shippingAddress(), ...$changes]])
            ->assertUnprocessable()
            ->assertJsonValidationErrors($field);

        $this->assertDatabaseEmpty('orders');
    })->with([
        'no recipient' => [['recipient_name' => ''], 'shipping_address.recipient_name'],
        'no line1' => [['line1' => ''], 'shipping_address.line1'],
        'no city' => [['city' => ''], 'shipping_address.city'],
        'no postal code' => [['postal_code' => ''], 'shipping_address.postal_code'],
        'country is not ISO-2' => [['country' => 'Egypt'], 'shipping_address.country'],
        'unknown key' => [['is_admin' => true], 'shipping_address'],
    ]);
});

describe('US1 AC4 FR-023 same cart again', function () {
    it('returns 200 with the same order and payment page', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 5, quantity: 2);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);

        $first = $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();
        $second = $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertOk();

        expect($second->json('data'))->toBe([...$first->json('data'), 'reused' => true])
            ->and(Order::query()->count())->toBe(1)
            ->and($variant->fresh()->reserved)->toBe(2)
            ->and($stripe->requests)->toHaveCount(1);
    });

    it('ships the reused order to the address sent last', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        variantInCartOf($shopper, $store, stock: 5, quantity: 2);
        fakeStripeSessions();
        Sanctum::actingAs($shopper);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress('1 Wrong St')])->assertCreated();
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress('2 Right St')])->assertOk();

        expect(Order::query()->sole()->shipping_address['line1'])->toBe('2 Right St');
    });

    it('reuses the order only while 5 minutes of its reservation are left', function (int $minutesLater, int $status, int $orderCount) {
        $this->freezeSecond();
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        variantInCartOf($shopper, $store, stock: 5, quantity: 2);
        fakeStripeSessions();
        Sanctum::actingAs($shopper);
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();

        $this->travel($minutesLater)->minutes();

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertStatus($status);
        expect(Order::query()->count())->toBe($orderCount);
    })->with([
        '5 minutes left' => [26, 200, 1],
        '4 minutes left' => [27, 201, 2],
    ]);

    it('returns 429 while another checkout of the same cart is still being prepared', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        config(['commerce.checkout_lock_wait_seconds' => 0]);
        Cache::lock("checkout:{$shopper->id}:{$store->id}", 60)->get();
        Sanctum::actingAs($shopper);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertTooManyRequests()
            ->assertHeader('Retry-After', '5')
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');

        $this->assertDatabaseEmpty('orders');
    });
});

describe('US1 AC5 FR-023 changed cart', function () {
    it('closes the old payment session first, expires the old order and creates a new one', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 3, quantity: 3);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();
        CartItem::query()->where('variant_id', $variant->id)->update(['quantity' => 2]);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertCreated()
            ->assertJsonPath('data.reused', false)
            ->assertJsonPath('data.checkout_url', 'https://checkout.stripe.test/cs_test_2');

        [$oldOrder, $newOrder] = Order::query()->orderBy('id')->get()->all();
        expect($oldOrder)->status->toBe(OrderStatus::Expired)->payment_status->toBe(PaymentStatus::Unpaid)
            ->and($newOrder->status)->toBe(OrderStatus::PendingPayment)
            ->and($variant->fresh()->reserved)->toBe(2);
        expect(OrderStatusChange::query()->where('order_id', $oldOrder->id)->where('to_value', 'expired')->sole())
            ->reason->toBe(OrderStatusReason::CustomerAbandoned)
            ->actor_type->toBe(OrderActorType::Customer);
        expect($stripe->requests)->toHaveCount(3)
            ->and($stripe->requests[1])->toBeInstanceOf(ExpireSessionRequest::class)->checkoutSessionId->toBe('cs_test_1')
            ->and($stripe->requests[2]->idempotencyKey)->toBe("checkout-order-{$newOrder->id}");
    });

    it('SC-008 replaces the order when a price changed, so the old total is never charged', function (int $newPriceCents, int $newTotalCents) {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 5, quantity: 2, priceCents: 14000);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();
        $variant->update(['price_cents' => $newPriceCents]);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertCreated()
            ->assertJsonPath('data.reused', false);

        [$oldOrder, $newOrder] = Order::query()->orderBy('id')->get()->all();
        expect($oldOrder->status)->toBe(OrderStatus::Expired)
            ->and($newOrder)->status->toBe(OrderStatus::PendingPayment)->grand_total_cents->toBe($newTotalCents)
            ->and($stripe->requests[1])->toBeInstanceOf(ExpireSessionRequest::class)->checkoutSessionId->toBe('cs_test_1')
            ->and($stripe->requests[2]->amountCents)->toBe($newTotalCents)
            ->and($variant->fresh()->reserved)->toBe(2);
    })->with([
        'higher price' => [14500, 34560], // 29000 + 1500 shipping + 4060 tax
        'lower price' => [10000, 24300], // 20000 + 1500 shipping + 2800 tax
    ]);

    it('returns 409 ORDER_ALREADY_PAID and changes nothing when the old session was already paid', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        $this->mock(StripeGateway::class, function (MockInterface $stripe) {
            $stripe->shouldReceive('createCheckoutSession')->once()->andReturn(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.test/cs_test_1']);
            $stripe->shouldReceive('expireCheckoutSession')->once()->andReturnUsing(fn (ExpireSessionRequest $request) => throw new CheckoutSessionCompleted($request->orderNumber));
        });
        Sanctum::actingAs($shopper);
        $paidNumber = $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated()->json('data.number');
        CartItem::query()->where('variant_id', $variant->id)->update(['quantity' => 2]);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertConflict()
            ->assertJsonPath('code', 'ORDER_ALREADY_PAID')
            ->assertJsonPath('details', ['order_number' => $paidNumber]);

        expect(Order::query()->sole()->status)->toBe(OrderStatus::PendingPayment)
            ->and($variant->fresh()->reserved)->toBe(1);
    });
});

describe('US1 AC6 FR-024 failed checkouts', function () {
    it('returns 422 INSUFFICIENT_STOCK with the short variants and holds nothing', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $inStock = variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        $short = variantInCartOf($shopper, $store, stock: 1, quantity: 2);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'INSUFFICIENT_STOCK')
            ->assertJsonPath('details.variant_ids', [$short->id]);

        $this->assertDatabaseEmpty('orders');
        $this->assertDatabaseEmpty('inventory_movements');
        expect($inStock->fresh()->reserved)->toBe(0)
            ->and($short->fresh()->reserved)->toBe(0)
            ->and($stripe->requests)->toBe([]);
    });

    it('returns 502, releases the stock and expires the order when Stripe fails', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 5, quantity: 2);
        $this->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('createCheckoutSession')->once()->andThrow(new PaymentProviderUnavailable));
        Sanctum::actingAs($shopper);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertStatus(502)
            ->assertJsonPath('code', 'PAYMENT_PROVIDER_UNAVAILABLE');

        expect(Order::query()->sole()->status)->toBe(OrderStatus::Expired)
            ->and($variant->fresh())->on_hand->toBe(5)->reserved->toBe(0)
            ->and($shopper->cartItems()->count())->toBe(1);
    });

    it('returns 422 CART_EMPTY without items from that store', function () {
        $store = Store::factory()->sellable()->create();
        Sanctum::actingAs(User::factory()->create());

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'CART_EMPTY');
    });

    it('returns 404 STORE_UNAVAILABLE and keeps the cart when the store is suspended mid-checkout', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        $this->mock(StripeGateway::class, function (MockInterface $stripe) use ($store) {
            $stripe->shouldReceive('createCheckoutSession')->once()->andReturn(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.test/cs_test_1']);
            // The admin suspends the store after the request has already found it sellable.
            $stripe->shouldReceive('expireCheckoutSession')->once()->andReturnUsing(function () use ($store): void {
                Store::query()->whereKey($store->id)->update(['status' => StoreStatus::Suspended]);
            });
        });
        Sanctum::actingAs($shopper);
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();
        CartItem::query()->where('variant_id', $variant->id)->update(['quantity' => 2]);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE');

        expect(Order::query()->where('status', OrderStatus::PendingPayment)->count())->toBe(0)
            ->and($variant->fresh()->reserved)->toBe(0)
            ->and($shopper->cartItems()->sole()->quantity)->toBe(2);
    });
});

describe('an order that ends while its payment page is being opened', function () {
    it('keeps the page\'s id on the order but gives out no address', function (Closure $endTheOrder, int $status, string $code, ?string $retryAfter) {
        $response = checkoutWhoseOrderEndsWhileThePageOpens($endTheOrder);

        $response->assertStatus($status)->assertJsonPath('code', $code);
        expect($response->headers->get('Retry-After'))->toBe($retryAfter)
            ->and($response->getContent())->not->toContain('checkout.stripe.test');
        expect(Order::query()->sole())
            ->status->toBe(OrderStatus::Expired)
            ->stripe_checkout_session_id->toBe('cs_test_1');
        expect(InventoryMovement::query()->where('type', InventoryMovementType::Release)->count())->toBe(1);
    })->with([
        'the store was suspended' => [fn (Order $order) => suspendStore($order->store), 404, 'STORE_UNAVAILABLE', null],
        'the store still sells' => [
            fn (Order $order) => app(CloseUnpaidOrder::class)->handle($order, OrderStatusReason::CustomerAbandoned),
            429,
            'TOO_MANY_REQUESTS',
            '5',
        ],
    ]);

    it('refunds a payment made on a page that was saved after its order ended', function () {
        Queue::fake([RefundOrder::class]);
        checkoutWhoseOrderEndsWhileThePageOpens(fn (Order $order) => suspendStore($order->store));
        $order = Order::query()->sole();
        // The webhook needs the real gateway again, to verify Stripe's signature.
        $this->app->forgetInstance(StripeGateway::class);

        deliverPaidSession($order, sessionChanges: ['amount_total' => $order->grand_total_cents]);

        expect($order->fresh())
            ->status->toBe(OrderStatus::Expired)
            ->payment_status->toBe(PaymentStatus::RefundPending);
        Queue::assertPushed(RefundOrder::class, 1);
    });
});

describe('missing settings', function () {
    it('returns 500 before it reserves stock or calls Stripe', function (string $setting) {
        config([$setting => null]);
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertInternalServerError();

        $this->assertDatabaseEmpty('orders');
        expect($variant->fresh()->reserved)->toBe(0)
            ->and($stripe->requests)->toBe([]);
    })->with([
        'FRONTEND_URL' => ['app.frontend_url'],
        'STRIPE_PMC_ID' => ['services.stripe.payment_method_configuration'],
    ]);

    it('still returns 200 with the pending order of an unchanged cart', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        fakeStripeSessions();
        Sanctum::actingAs($shopper);
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();
        config(['app.frontend_url' => null, 'services.stripe.payment_method_configuration' => null]);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertOk()
            ->assertJsonPath('data.reused', true);
    });

    it('returns 500 and leaves the old order and its payment page open when the cart changed', function () {
        $shopper = User::factory()->create();
        $store = Store::factory()->sellable()->create();
        $variant = variantInCartOf($shopper, $store, stock: 5, quantity: 1);
        $stripe = fakeStripeSessions();
        Sanctum::actingAs($shopper);
        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertCreated();
        CartItem::query()->where('variant_id', $variant->id)->update(['quantity' => 2]);
        config(['services.stripe.payment_method_configuration' => null]);

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertInternalServerError();

        expect(Order::query()->sole()->status)->toBe(OrderStatus::PendingPayment)
            ->and($variant->fresh()->reserved)->toBe(1)
            ->and($stripe->requests)->toHaveCount(1);
    });
});

describe('US1 checkout access', function () {
    it('FR-042 returns 429 for the 11th request in a minute, whatever the number of quotes', function () {
        $store = Store::factory()->sellable()->create();
        Sanctum::actingAs(User::factory()->create());

        foreach (range(1, 11) as $quote) {
            $this->getJson("/api/checkout/{$store->slug}/quote")->assertUnprocessable();
        }

        foreach (range(1, 10) as $attempt) {
            $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])->assertUnprocessable();
        }

        $this->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertTooManyRequests()
            ->assertJsonPath('code', 'TOO_MANY_REQUESTS');
    });

    it('returns 401 without a token', function () {
        $this->postJson('/api/checkout/acme', ['shipping_address' => shippingAddress()])->assertUnauthorized();
    });
});
