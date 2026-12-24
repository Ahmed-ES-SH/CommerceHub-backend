<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Stores\Models\Store;

/*
 * A suspended seller can read everything and change nothing but fulfillment (US6 AC5, FR-008). A
 * refused change is refused before the record is looked up, so the ids need not exist.
 */

it('returns 403 STORE_NOT_WRITABLE for every change by a suspended seller', function (string $method, string $path) {
    $store = Store::factory()->suspended()->create();

    $this->actingAs($store->owner)->json($method, "/api/vendor/{$path}")
        ->assertForbidden()
        ->assertJsonPath('code', 'STORE_NOT_WRITABLE');
})->with([
    'edit the store' => ['PATCH', 'store'],
    'delete the store' => ['DELETE', 'store'],
    'upload a logo' => ['POST', 'store/logo'],
    'remove the logo' => ['DELETE', 'store/logo'],
    'send the store again' => ['POST', 'store/resubmit'],
    'add a product' => ['POST', 'products'],
    'edit a product' => ['PATCH', 'products/1'],
    'delete a product' => ['DELETE', 'products/1'],
    'add a photo' => ['POST', 'products/1/images'],
    'edit a photo' => ['PATCH', 'products/1/images/1'],
    'remove a photo' => ['DELETE', 'products/1/images/1'],
    'add a variant' => ['POST', 'products/1/variants'],
    'edit a variant' => ['PATCH', 'products/1/variants/1'],
    'adjust stock' => ['POST', 'variants/1/stock-adjustments'],
    'adjust a product\'s stock' => ['POST', 'products/1/stock-adjustments'],
    'rename option names' => ['POST', 'products/1/option-renames'],
    'cancel an order' => ['POST', 'orders/CH-000001/cancel'],
]);

it('still moves the delivery of an order for a suspended seller', function () {
    $order = paidOrder();
    suspendStore($order->store);

    $this->actingAs($order->store->owner)
        ->postJson("/api/vendor/orders/{$order->number}/fulfillment", ['to' => 'processing'])
        ->assertOk()
        ->assertJsonPath('data.fulfillment_status', 'processing');
});

it('still answers the reads of a suspended seller', function (string $path) {
    $store = Store::factory()->suspended()->create();
    $product = Product::factory()->for($store)->create();

    $this->actingAs($store->owner)
        ->getJson('/api/vendor/'.str_replace('{product}', (string) $product->id, $path))
        ->assertOk();
})->with(['store', 'store/history', 'balance', 'ledger', 'payouts', 'products', 'products/{product}', 'inventory/movements', 'orders']);
