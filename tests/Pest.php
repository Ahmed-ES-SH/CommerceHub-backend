<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\ReserveStock;
use App\Domain\Orders\Actions\AdvanceFulfillment;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Payments\Data\CheckoutSessionRequest;
use App\Domain\Payments\Data\ExpireSessionRequest;
use App\Domain\Payments\Models\PaymentEvent;
use App\Domain\Payments\StripeGateway;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Database');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Runs a statement that may violate a database rule and returns the resulting QueryException, or
 * null when it succeeded. The statement runs inside a savepoint, so a rejected statement does not
 * abort the test's wrapping PostgreSQL transaction.
 */
function databaseErrorOf(Closure $statement): ?QueryException
{
    try {
        DB::transaction($statement);
    } catch (QueryException $exception) {
        return $exception;
    }

    return null;
}

/**
 * Every ordered pair of distinct enum cases, labelled "from -> to", with whether it is legal.
 *
 * @param  class-string<BackedEnum>  $enum
 * @param  list<array{string, string}>  $legalPairs
 * @return array<string, array{BackedEnum, BackedEnum, bool}>
 */
function transitionMatrix(string $enum, array $legalPairs): array
{
    $matrix = [];

    foreach ($enum::cases() as $from) {
        foreach ($enum::cases() as $to) {
            if ($from !== $to) {
                $matrix["{$from->value} -> {$to->value}"] = [$from, $to, in_array([$from->value, $to->value], $legalPairs, true)];
            }
        }
    }

    return $matrix;
}

/**
 * Builds a Stripe-Signature header for the payload, as Stripe would sign it.
 */
function stripeSignature(string $payload, string $secret, ?int $timestamp = null): string
{
    $timestamp ??= time();

    return "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", $secret);
}

/**
 * Signs the user in with a new token, as one more device would. The guard is reset, so the next
 * request loads the user from the database again.
 */
function onNewDevice(User $user): TestCase
{
    return withDeviceToken($user->createToken('bff')->plainTextToken);
}

function withDeviceToken(string $token): TestCase
{
    app('auth')->forgetGuards();

    return test()->withToken($token);
}

/**
 * Collects everything written to the log from now on, with the stack traces of logged exceptions.
 *
 * @return ArrayObject<int, string>
 */
function captureLogs(): ArrayObject
{
    $lines = new ArrayObject;

    Event::listen(MessageLogged::class, function (MessageLogged $logged) use ($lines): void {
        $context = array_map(fn (mixed $value) => $value instanceof Throwable ? (string) $value : json_encode($value), $logged->context);
        $lines->append($logged->message.' '.implode(' ', $context));
    });

    return $lines;
}

/**
 * A pending order for 2 of 5 units, reserved, with the same line still in the shopper's cart
 * and an open payment page.
 *
 * @param  array<string, mixed>  $attributes
 */
function reservedOrder(array $attributes = []): Order
{
    $order = Order::factory()->pendingPayment()->create([
        'grand_total_cents' => 12900,
        'platform_fee_cents' => 500,
        'stripe_checkout_session_id' => 'cs_test_'.Str::random(12),
        'checkout_url' => 'https://checkout.stripe.test',
        ...$attributes,
    ]);
    $variant = ProductVariant::factory()
        ->for(Product::factory()->active()->state(['store_id' => $order->store_id]))
        ->withStock(5)
        ->create();
    OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => 2]);
    CartItem::factory()->create(['user_id' => $order->user_id, 'variant_id' => $variant->id, 'quantity' => 2]);
    app(ReserveStock::class)->handle($order, OrderActorType::Customer, $order->user_id);

    return $order->refresh();
}

/**
 * @return array<string, string>
 */
function shippingAddress(string $line1 = '1 Nile St'): array
{
    return ['recipient_name' => 'Mona Adel', 'line1' => $line1, 'city' => 'Cairo', 'postal_code' => '11511', 'country' => 'EG'];
}

/**
 * Records which payment pages Stripe is asked to close, in order; the closure can answer differently.
 *
 * @param  (Closure(ExpireSessionRequest): void)|null  $answer
 * @return ArrayObject<int, string> session ids
 */
function recordClosedPages(?Closure $answer = null): ArrayObject
{
    $sessionIds = new ArrayObject;

    test()->mock(StripeGateway::class, fn (MockInterface $stripe) => $stripe->shouldReceive('expireCheckoutSession')
        ->andReturnUsing(function (ExpireSessionRequest $request) use ($sessionIds, $answer): void {
            $sessionIds->append($request->checkoutSessionId);
            $answer?->__invoke($request);
        }));

    return $sessionIds;
}

/**
 * Suspends the store through its only writer, which also queues the ending of its unpaid orders.
 */
function suspendStore(Store $store): void
{
    app(ChangeStoreStatus::class)->handle($store, StoreStatus::Suspended, StoreActorType::System, reason: 'Counterfeit goods');
}

/**
 * Delivers an event about the Stripe object through the signed webhook.
 *
 * @param  array<string, mixed>  $stripeObject
 */
function deliverStripeEvent(string $type, string $eventId, array $stripeObject): PaymentEvent
{
    config(['services.stripe.webhook_secret' => 'whsec_platform']);
    $payload = json_encode([
        'id' => $eventId,
        'object' => 'event',
        'type' => $type,
        'created' => now()->timestamp,
        'livemode' => false,
        'data' => ['object' => $stripeObject],
    ]);

    test()->call('POST', '/api/webhooks/stripe', server: [
        'HTTP_STRIPE_SIGNATURE' => stripeSignature($payload, 'whsec_platform'),
        'CONTENT_TYPE' => 'application/json',
    ], content: $payload)->assertOk();

    return PaymentEvent::query()->where('stripe_event_id', $eventId)->sole();
}

/**
 * A landing page section as it is stored.
 *
 * @param  array<string, mixed>  $props
 * @return array{id: string, type: string, props: array<string, mixed>}
 */
function pageSection(string $type, array $props): array
{
    return ['id' => (string) Str::uuid(), 'type' => $type, 'props' => $props];
}

/**
 * Adds many active products in one statement, without variants or photos.
 *
 * @return list<int> their ids, oldest first
 */
function insertActiveProducts(Store $store, int $count): array
{
    $categoryId = Category::factory()->subcategory()->create()->id;

    DB::table('products')->insert(array_map(fn (int $number): array => [
        'store_id' => $store->id,
        'category_id' => $categoryId,
        'name' => "Bulk product {$number}",
        'slug' => "bulk-product-{$number}",
        'status' => 'active',
    ], range(1, $count)));

    return $store->products()->orderBy('id')->pluck('id')->all();
}

/**
 * The product's featuring as the database holds it now.
 *
 * @return array{status: string, nominated_at: ?string, featured_at: ?string, reviewer: ?int}
 */
function featuredColumns(Product $product): array
{
    $saved = Product::query()->findOrFail($product->id);

    return [
        'status' => $saved->featured_status->value,
        'nominated_at' => $saved->featured_nominated_at?->toDateTimeString(),
        'featured_at' => $saved->featured_at?->toDateTimeString(),
        'reviewer' => $saved->featured_reviewed_by,
    ];
}

/**
 * Delivers a Checkout Session event of the order's own session.
 *
 * @param  array<string, mixed>  $sessionChanges  overrides of the Checkout Session in the payload
 */
function deliverSessionEvent(Order $order, string $type, string $eventId = 'evt_1', array $sessionChanges = []): PaymentEvent
{
    return deliverStripeEvent($type, $eventId, [
        'id' => $order->stripe_checkout_session_id,
        'object' => 'checkout.session',
        'payment_status' => 'unpaid',
        'metadata' => ['order_id' => (string) $order->id],
        ...$sessionChanges,
    ]);
}

/**
 * The same for a session that Stripe reports as paid, by default with the total of reservedOrder().
 *
 * @param  array<string, mixed>  $sessionChanges
 */
function deliverPaidSession(
    Order $order,
    string $eventId = 'evt_paid_1',
    array $sessionChanges = [],
    string $type = 'checkout.session.completed',
): PaymentEvent {
    return deliverSessionEvent($order, $type, $eventId, [
        'amount_total' => 12900,
        'currency' => 'usd',
        'payment_status' => 'paid',
        'payment_intent' => 'pi_test_1',
        ...$sessionChanges,
    ]);
}

/**
 * reservedOrder() once its payment arrived: confirmed, 2 units sold, 3 left on hand and the store
 * credited with 12400 cents.
 */
function paidOrder(): Order
{
    $order = reservedOrder();
    deliverPaidSession($order);

    return $order->refresh();
}

/**
 * Moves a paid order's delivery forward to the step, one step at a time, as its seller.
 */
function advanceDelivery(Order $order, FulfillmentStatus $to): Order
{
    $vendorId = $order->store->owner_id;

    foreach (array_slice(FulfillmentStatus::cases(), 1, array_search($to, FulfillmentStatus::cases(), true)) as $step) {
        app(AdvanceFulfillment::class)->handle($order, $step, $vendorId);
    }

    return $order;
}

/**
 * Puts the quantity of a new variant of the store into the shopper's cart.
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
 * A signed-in shopper with two units of one store's variant in the cart, and a fake Stripe.
 *
 * @return array{User, Store, object}
 */
function shopperAtCheckout(int $priceCents = 14000): array
{
    $shopper = User::factory()->create();
    $store = Store::factory()->sellable()->create();
    variantInCartOf($shopper, $store, stock: 10, quantity: 2, priceCents: $priceCents);
    Sanctum::actingAs($shopper);

    return [$shopper, $store, fakeStripeSessions()];
}

function checkOutWithCode(Store $store, ?string $couponCode): TestResponse
{
    return test()->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress(), 'coupon_code' => $couponCode]);
}

/**
 * A coupon of the store with one use, which a paid order of the buyer holds.
 *
 * @param  User|null  $buyer  null for some other shopper
 * @param  array<string, mixed>  $attributes  of the coupon
 */
function couponHeldByAPaidOrder(Store $store, ?User $buyer = null, array $attributes = []): Coupon
{
    $coupon = Coupon::factory()->for($store)->create(['used_count' => 1, ...$attributes]);
    Order::factory()->for($buyer ?? User::factory()->create())->for($store)->paid()
        ->create(['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);

    return $coupon;
}

/**
 * Signs in as the store's seller.
 */
function actingAsSellerOf(Store $store): Store
{
    Sanctum::actingAs($store->owner);

    return $store;
}

/**
 * An order of the coupon's store that points to the coupon. It takes no use of its own.
 *
 * @param  array<string, mixed>  $attributes
 */
function orderWithCoupon(Coupon $coupon, array $attributes = []): Order
{
    return Order::factory()->paid()->create([
        'store_id' => $coupon->store_id,
        'coupon_id' => $coupon->id,
        'coupon_code' => $coupon->code,
        ...$attributes,
    ]);
}

/**
 * Asserts the coupon's `used_count`, which is also the number of its orders that aren't expired.
 */
function expectCouponUses(Coupon $coupon, int $uses): void
{
    $holdingOrders = Order::query()->where('coupon_id', $coupon->id)->whereNot('status', OrderStatus::Expired)->count();

    expect($coupon->fresh()->used_count)->toBe($uses)
        ->and($holdingOrders)->toBe($uses);
}

/**
 * An order of the store paid through the webhook, so confirmed and credited to the store, with 2
 * units of a new product. It totals the subtotal + 2900, with a fee of 500.
 */
function payStoreOrder(Store $store, int $subtotalCents): Order
{
    $order = reservedOrder(['store_id' => $store->id, 'subtotal_cents' => $subtotalCents, 'grand_total_cents' => $subtotalCents + 2900]);
    deliverPaidSession($order, "evt_paid_{$order->id}", ['amount_total' => $subtotalCents + 2900, 'payment_intent' => "pi_{$order->id}"]);

    return $order->refresh();
}
