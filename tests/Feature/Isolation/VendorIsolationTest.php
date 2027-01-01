<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as ApiRoute;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/helpers.php';

/*
 * One seller against another's records (NFR-TEN-1..4, SC-007). Another store's record answers
 * 404 NOT_FOUND, never 403, and stays as it is. The owner then sends the same request, so a request
 * refused for its body can't pass as a refusal.
 *
 * Another store's ids and codes in a body or a filter, and most lists, are tested beside their
 * features; only what those leave out is here.
 */

/**
 * A product of the store on sale, with one option in stock and one photo.
 *
 * @return array{ProductVariant, ProductImage}
 */
function stockedProductOf(Store $store): array
{
    $variant = ProductVariant::factory()
        ->for(Product::factory()->for($store)->active())
        ->withStock(10)
        ->create(['attributes' => ['size' => 'M'], 'options_signature' => 'size:m']);

    return [$variant, ProductImage::factory()->for($variant->product)->create()];
}

/**
 * An order of the store paid through the webhook, so it can be delivered and cancelled.
 */
function paidOrderOf(Store $store): Order
{
    $order = reservedOrder(['store_id' => $store->id]);
    deliverPaidSession($order);

    return $order->refresh();
}

/**
 * One row for each seller route with a record in its address. It makes the owner's record and
 * answers the ids for the address, in order, with a body that the route takes.
 *
 * @return array<string, Closure(Store): array{list<int|string>, array<string, mixed>}>
 */
function sellerRecordRoutes(): array
{
    return [
        'GET api/vendor/products/{product}' => fn (Store $owner) => [[stockedProductOf($owner)[0]->product_id], []],
        'PATCH api/vendor/products/{product}' => fn (Store $owner) => [[stockedProductOf($owner)[0]->product_id], ['name' => 'Renamed']],
        'DELETE api/vendor/products/{product}' => fn (Store $owner) => [[stockedProductOf($owner)[0]->product_id], []],
        'POST api/vendor/products/{product}/featured-nomination' => fn (Store $owner) => [[stockedProductOf($owner)[0]->product_id], []],
        'POST api/vendor/products/{product}/images' => fn (Store $owner) => [
            [stockedProductOf($owner)[0]->product_id],
            ['image' => UploadedFile::fake()->image('photo.jpg', 600, 400)],
        ],
        'PATCH api/vendor/products/{product}/images/{imageId}' => function (Store $owner) {
            [$variant, $image] = stockedProductOf($owner);

            return [[$variant->product_id, $image->id], ['alt_text' => 'From the front']];
        },
        'DELETE api/vendor/products/{product}/images/{imageId}' => function (Store $owner) {
            [$variant, $image] = stockedProductOf($owner);

            return [[$variant->product_id, $image->id], []];
        },
        'POST api/vendor/products/{product}/variants' => fn (Store $owner) => [
            [stockedProductOf($owner)[0]->product_id],
            ['sku' => 'SIZE-L', 'attributes' => ['size' => 'L'], 'price_cents' => 3000],
        ],
        'PATCH api/vendor/products/{product}/variants/{variantId}' => function (Store $owner) {
            [$variant] = stockedProductOf($owner);

            return [[$variant->product_id, $variant->id], ['price_cents' => 3000]];
        },
        'POST api/vendor/products/{product}/stock-adjustments' => function (Store $owner) {
            [$variant] = stockedProductOf($owner);

            return [[$variant->product_id], ['changes' => [['variant_id' => $variant->id, 'delta' => 1, 'on_hand_seen' => 10]]]];
        },
        'POST api/vendor/products/{product}/option-renames' => fn (Store $owner) => [
            [stockedProductOf($owner)[0]->product_id],
            ['renames' => [['from' => 'size', 'to' => 'fit']]],
        ],
        'POST api/vendor/variants/{variantId}/stock-adjustments' => fn (Store $owner) => [
            [stockedProductOf($owner)[0]->id],
            ['delta' => 2, 'note' => 'Recount'],
        ],
        'GET api/vendor/coupons/{coupon}' => fn (Store $owner) => [[Coupon::factory()->for($owner)->create()->id], []],
        'PATCH api/vendor/coupons/{coupon}' => fn (Store $owner) => [[Coupon::factory()->for($owner)->create()->id], ['amount_cents' => 700]],
        'DELETE api/vendor/coupons/{coupon}' => fn (Store $owner) => [[Coupon::factory()->for($owner)->create()->id], []],
        'GET api/vendor/orders/{number}' => fn (Store $owner) => [[paidOrderOf($owner)->number], []],
        'POST api/vendor/orders/{number}/fulfillment' => fn (Store $owner) => [[paidOrderOf($owner)->number], ['to' => 'processing']],
        'POST api/vendor/orders/{number}/cancel' => fn (Store $owner) => [[paidOrderOf($owner)->number], []],
    ];
}

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
    // Only these: the webhook that pays an order runs from the queue.
    Queue::fake([RefundOrder::class, RevalidateStorefront::class]);

    $this->owner = Store::factory()->sellable()->create();
    $this->intruder = Store::factory()->sellable()->create();
});

it('has a row for every seller route with a record in its address', function () {
    expectRowForEveryRoute(
        array_keys(sellerRecordRoutes()),
        apiRouteList(fn (ApiRoute $route) => isInArea($route, 'vendor') && $route->parameterNames() !== []),
    );
});

it('answers 404 to another seller and changes nothing, though the owner may send the same request', function (string $route, Closure $arrange) {
    [$ids, $body] = $arrange($this->owner);
    [$method, $address] = requestFor($route, $ids);
    $before = storeRecords($this->owner);

    actingAsSellerOf($this->intruder);
    $this->json($method, $address, $body)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

    expect(storeRecords($this->owner))->toEqual($before)
        ->and(Storage::disk('images')->allFiles())->toBe([]);

    actingAsSellerOf($this->owner);
    $this->json($method, $address, $body)->assertSuccessful();
})->with(collect(sellerRecordRoutes())->map(fn (Closure $arrange, string $route) => [$route, $arrange])->all());

it("answers 404 to a seller who names another store's photo or option beside their own product", function (string $route, Closure $arrange) {
    [$ownVariant, $ownImage] = stockedProductOf($this->intruder);
    [$othersVariant, $othersImage] = stockedProductOf($this->owner);
    [$ids, $body] = $arrange($ownVariant->product_id, $othersVariant, $othersImage);
    [$method, $address] = requestFor($route, $ids);
    $before = [storeRecords($this->owner), storeRecords($this->intruder)];
    actingAsSellerOf($this->intruder);

    $this->json($method, $address, $body)->assertNotFound()->assertJsonPath('code', 'NOT_FOUND');

    expect([storeRecords($this->owner), storeRecords($this->intruder)])->toEqual($before);

    [$ids, $body] = $arrange($ownVariant->product_id, $ownVariant, $ownImage);
    [$method, $address] = requestFor($route, $ids);
    $this->json($method, $address, $body)->assertSuccessful();
})->with([
    'editing a photo' => [
        'PATCH api/vendor/products/{product}/images/{imageId}',
        fn (int $productId, ProductVariant $variant, ProductImage $image) => [[$productId, $image->id], ['alt_text' => 'Taken over']],
    ],
    'removing a photo' => [
        'DELETE api/vendor/products/{product}/images/{imageId}',
        fn (int $productId, ProductVariant $variant, ProductImage $image) => [[$productId, $image->id], []],
    ],
    'editing an option' => [
        'PATCH api/vendor/products/{product}/variants/{variantId}',
        fn (int $productId, ProductVariant $variant) => [[$productId, $variant->id], ['price_cents' => 1]],
    ],
    "changing an option's stock" => [
        'POST api/vendor/products/{product}/stock-adjustments',
        fn (int $productId, ProductVariant $variant) => [
            [$productId],
            ['changes' => [['variant_id' => $variant->id, 'delta' => 1, 'on_hand_seen' => 10]]],
        ],
    ],
]);

it("lists no stock history for another store's option", function () {
    [$variant] = stockedProductOf($this->owner);
    InventoryMovement::factory()->create(['variant_id' => $variant->id]);
    $address = "/api/vendor/inventory/movements?variant_id={$variant->id}";

    actingAsSellerOf($this->intruder);
    $this->getJson($address)->assertOk()->assertJsonCount(0, 'data');

    actingAsSellerOf($this->owner);
    $this->getJson($address)->assertOk()->assertJsonCount(1, 'data');
});

it("lists only the seller's own orders, also when searching for another store's number", function () {
    $others = OrderItem::factory()->for(Order::factory()->paid()->for($this->owner))->create()->order;
    $own = OrderItem::factory()->for(Order::factory()->paid()->for($this->intruder))->create()->order;
    actingAsSellerOf($this->intruder);

    $this->getJson('/api/vendor/orders')->assertOk()->assertJsonPath('data.*.number', [$own->number]);
    $this->getJson("/api/vendor/orders?q={$others->number}")->assertOk()->assertJsonPath('data', []);
});

it("lists only the history of the seller's own store", function () {
    StoreStatusChange::factory()->for($this->owner)->create(['reason' => 'Of the other store']);
    StoreStatusChange::factory()->for($this->intruder)->create(['reason' => 'Of this store']);
    actingAsSellerOf($this->intruder);

    $this->getJson('/api/vendor/store/history')->assertOk()->assertJsonPath('data.*.reason', ['Of this store']);
});
