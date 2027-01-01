<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/helpers.php';

/*
 * One shopper against another's orders and cart (NFR-TEN-1..4, SC-007). Another shopper's order
 * answers 404 NOT_FOUND and stays as it is. The cart routes name an option, not a line: they act on
 * the caller's own cart, so they answer 200 and the other shopper's line stays.
 */

/**
 * One row for each order route, which makes an order that the route can act on.
 *
 * @return array<string, Closure(): Order>
 */
function shopperOrderRoutes(): array
{
    return [
        'GET api/orders/{number}' => fn () => paidOrder(),
        'GET api/orders/{number}/status' => fn () => paidOrder(),
        'POST api/orders/{number}/abandon' => fn () => reservedOrder(),
        'POST api/orders/{number}/cancel' => fn () => paidOrder(),
    ];
}

/**
 * One row for each cart route: the body sent and the caller's quantity afterwards.
 *
 * @return array<string, array{array<string, int>, ?int}>
 */
function shopperCartRoutes(): array
{
    return [
        'PUT api/cart/items/{variantId}' => [['quantity' => 5], 5],
        'DELETE api/cart/items/{variantId}' => [[], null],
    ];
}

function cartQuantityOf(User $shopper, ProductVariant $variant): ?int
{
    return CartItem::query()->where('user_id', $shopper->id)->where('variant_id', $variant->id)->value('quantity');
}

beforeEach(function () {
    Queue::fake([RefundOrder::class, RevalidateStorefront::class]);
});

it('has a row for every shopper route with a record in its address', function () {
    // These name no one's record: a store address is asked whether it is free, and a checkout is of
    // an open store, priced from the caller's own cart.
    $withoutARecord = ['GET api/store-slugs/{slug}', 'GET api/checkout/{storeSlug}/quote', 'POST api/checkout/{storeSlug}'];

    expectRowForEveryRoute(
        [...array_keys(shopperOrderRoutes()), ...array_keys(shopperCartRoutes()), ...$withoutARecord],
        apiRouteList(fn (ApiRoute $route) => in_array('auth:sanctum', $route->gatherMiddleware(), true)
            && ! isInArea($route, 'vendor') && ! isInArea($route, 'admin')
            && $route->parameterNames() !== []),
    );
});

it('answers 404 to another shopper and changes nothing, though its shopper may send the same request', function (string $route, Closure $makeOrder) {
    $order = $makeOrder();
    // After the order: paying one runs the real webhook check.
    $closedPages = recordClosedPages();
    [$method, $address] = requestFor($route, [$order->number]);
    $before = storeRecords($order->store);

    Sanctum::actingAs(User::factory()->create());
    $this->json($method, $address)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

    expect(storeRecords($order->store))->toEqual($before)
        ->and($closedPages->getArrayCopy())->toBe([]);

    Sanctum::actingAs($order->user);
    $this->json($method, $address)->assertSuccessful();
})->with(collect(shopperOrderRoutes())->map(fn (Closure $makeOrder, string $route) => [$route, $makeOrder])->all());

it("changes only the caller's own cart, also for an option that another shopper holds", function (string $route, array $body, ?int $callersQuantity) {
    [$owner, $caller] = User::factory()->count(2)->create();
    $variant = variantInCartOf($owner, Store::factory()->sellable()->create(), stock: 10, quantity: 2);
    CartItem::factory()->for($caller)->create(['variant_id' => $variant->id, 'quantity' => 3]);
    [$method, $address] = requestFor($route, [$variant->id]);
    Sanctum::actingAs($caller);

    $this->json($method, $address, $body)->assertOk();

    expect(cartQuantityOf($owner, $variant))->toBe(2)
        ->and(cartQuantityOf($caller, $variant))->toBe($callersQuantity);
})->with(collect(shopperCartRoutes())->map(fn (array $row, string $route) => [$route, ...$row])->all());
