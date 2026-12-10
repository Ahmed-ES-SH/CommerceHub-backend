<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Facades\DB;

/*
 * Composite (store_id, id) foreign keys are the third line of tenant isolation (NFR-TEN-4,
 * research R15): even a bug in a scoped query cannot attach one store's row to another store.
 */

describe('NFR-TEN-4 composite tenant foreign keys', function () {
    beforeEach(function () {
        $this->storeA = Store::factory()->create();
        $this->storeB = Store::factory()->create();
        $this->variantOfB = ProductVariant::factory()->for(Product::factory()->for($this->storeB))->create();
    });

    it('rejects a cart item whose store_id differs from its variant store', function () {
        $error = databaseErrorOf(fn () => DB::table('cart_items')->insert([
            'user_id' => User::factory()->create()->id,
            'store_id' => $this->storeA->id,
            'variant_id' => $this->variantOfB->id,
            'quantity' => 1,
        ]));

        expect($error?->getMessage())->toContain('cart_items_variant_foreign');
    });

    it('rejects an order item for another store variant', function () {
        $order = Order::factory()->for($this->storeA)->create();

        $error = databaseErrorOf(fn () => DB::table('order_items')->insert([
            'order_id' => $order->id,
            'store_id' => $this->storeA->id,
            'variant_id' => $this->variantOfB->id,
            'product_name' => 'Hoodie',
            'sku' => 'HOODIE-M',
            'unit_price_cents' => 1000,
            'quantity' => 1,
            'line_total_cents' => 1000,
        ]));

        expect($error?->getMessage())->toContain('order_items_variant_foreign');
    });

    it('rejects an order item filed under another store than its order', function () {
        $order = Order::factory()->for($this->storeA)->create();

        $error = databaseErrorOf(fn () => DB::table('order_items')->insert([
            'order_id' => $order->id,
            'store_id' => $this->storeB->id,
            'variant_id' => $this->variantOfB->id,
            'product_name' => 'Hoodie',
            'sku' => 'HOODIE-M',
            'unit_price_cents' => 1000,
            'quantity' => 1,
            'line_total_cents' => 1000,
        ]));

        expect($error?->getMessage())->toContain('order_items_order_foreign');
    });

    it('rejects a product image filed under another store than its product', function () {
        $productOfB = $this->variantOfB->product;

        $error = databaseErrorOf(fn () => DB::table('product_images')->insert([
            'store_id' => $this->storeA->id,
            'product_id' => $productOfB->id,
            'object_key' => "products/{$this->storeA->id}/".fake()->uuid(),
            'width' => 800,
            'height' => 600,
        ]));

        expect($error?->getMessage())->toContain('product_images_product_foreign');
    });

    it('rejects an order that uses another store coupon', function () {
        $couponOfB = Coupon::factory()->for($this->storeB)->create();

        $error = databaseErrorOf(fn () => Order::factory()->for($this->storeA)->create([
            'coupon_id' => $couponOfB->id,
            'coupon_code' => $couponOfB->code,
            'discount_cents' => 1000,
            'grand_total_cents' => 11900,
        ]));

        expect($error?->getMessage())->toContain('orders_coupon_foreign');
    });
});
