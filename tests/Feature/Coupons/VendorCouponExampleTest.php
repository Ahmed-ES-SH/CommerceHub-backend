<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Stores\Models\Store;

/*
 * `GET /api/vendor/coupons/example` (contracts/vendor.md §The example cart): one cart without and
 * with the discount that the form holds.
 */

/**
 * A paid order of the coupon with the contract's two lines, 32200 cents in all.
 */
function orderOfTwoLines(Coupon $coupon): Order
{
    $order = orderWithCoupon($coupon, [
        'subtotal_cents' => 32200, 'discount_cents' => 0, 'shipping_cents' => 0,
        'tax_cents' => 4508, 'grand_total_cents' => 36708,
    ]);
    OrderItem::factory()->for($order)->create(['product_name' => 'Dinner plates', 'unit_price_cents' => 7200, 'quantity' => 4]);
    OrderItem::factory()->for($order)->create(['product_name' => 'Ramen bowl', 'unit_price_cents' => 3400, 'quantity' => 1]);

    return $order;
}

describe('US10 the example cart of an order', function () {
    it('prices the coupon\'s newest order with the rules in the query', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->percentage(5000)->create();
        $order = orderOfTwoLines($coupon);
        Order::factory()->expired()->for($store)->create([
            'coupon_id' => $coupon->id, 'coupon_code' => $coupon->code, 'created_at' => now()->addMinute(),
        ]);

        $this->getJson("/api/vendor/coupons/example?type=percentage&percent_bps=1000&min_subtotal_cents=5000&coupon_id={$coupon->id}")
            ->assertOk()
            ->assertJsonPath('data.kind', 'cart')
            ->assertJsonPath('data.order_number', $order->number)
            ->assertJsonPath('data.items.*.product_name', ['Dinner plates', 'Ramen bowl'])
            ->assertJsonPath('data.items.*.line_total_cents', [28800, 3400])
            ->assertJsonPath('data.without', [
                'totals' => [
                    'subtotal_cents' => 32200, 'discount_cents' => 0, 'shipping_cents' => 0,
                    'tax_cents' => 4508, 'grand_total_cents' => 36708,
                ],
                'items_after_discount_cents' => 32200,
                'vendor_share_cents' => 35098,
            ])
            ->assertJsonPath('data.with', [
                'totals' => [
                    'subtotal_cents' => 32200, 'discount_cents' => 3220, 'shipping_cents' => 1500,
                    'tax_cents' => 4057, 'grand_total_cents' => 34537,
                ],
                'items_after_discount_cents' => 28980,
                'vendor_share_cents' => 33088,
            ])
            ->assertJsonPath('data.shipping', 'lost')
            ->assertJsonPath('data.difference_cents', -2171);
    });

    it('says that the coupon\'s last order is below the minimum', function () {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $coupon = Coupon::factory()->for($store)->create();
        $order = orderOfTwoLines($coupon);

        $this->getJson("/api/vendor/coupons/example?type=fixed&amount_cents=100&min_subtotal_cents=32201&coupon_id={$coupon->id}")
            ->assertOk()
            ->assertJsonPath('data.kind', 'order_below_minimum')
            ->assertJsonPath('data.order_number', $order->number)
            ->assertJsonCount(2, 'data.items')
            ->assertJsonPath('data.subtotal_cents', 32200)
            ->assertJsonPath('data.min_subtotal_cents', 32201)
            ->assertJsonMissingPath('data.with');
    });
});

describe('US10 the example cart made from the products', function () {
    it('takes the first active variant of the newest active product, whatever its stock', function () {
        config(['commerce.image.disk' => 'public', 'filesystems.disks.public.url' => 'https://img.test']);
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        $active = fn (string $createdAt) => Product::factory()->for($store)->active()->create(['created_at' => $createdAt]);
        ProductVariant::factory()->for($active('2026-12-01'))->create();
        $product = $active('2026-12-02');
        ProductVariant::factory()->for($product)->archived()->create(['position' => 0, 'attributes' => ['Size' => 'S'], 'options_signature' => 'size:s']);
        ProductVariant::factory()->for($product)->create(['position' => 2, 'attributes' => ['Size' => 'L'], 'options_signature' => 'size:l']);
        $first = ProductVariant::factory()->for($product)->create(['position' => 1, 'price_cents' => 3400, 'attributes' => ['Size' => 'M'], 'options_signature' => 'size:m']);
        $photo = ProductImage::factory()->for($product)->create(['alt_text' => 'A bowl']);
        ProductVariant::factory()->for(Product::factory()->for($store)->create(['created_at' => '2026-12-03']))->create();
        $coupon = Coupon::factory()->for($store)->create();
        Order::factory()->expired()->for($store)->create(['coupon_id' => $coupon->id, 'coupon_code' => $coupon->code]);

        $this->getJson("/api/vendor/coupons/example?type=fixed&amount_cents=400&percent_bps=&min_subtotal_cents=&coupon_id={$coupon->id}")
            ->assertOk()
            ->assertJsonPath('data.kind', 'cart')
            ->assertJsonPath('data.order_number', null)
            ->assertJsonPath('data.items', [[
                'variant_id' => $first->id,
                'product_name' => $product->name,
                'variant_label' => 'M',
                'quantity' => 1,
                'line_total_cents' => 3400,
                'image' => ['urls' => [
                    '400' => "https://img.test/{$photo->object_key}_400.webp",
                    '800' => "https://img.test/{$photo->object_key}_800.webp",
                    '1600' => "https://img.test/{$photo->object_key}_1600.webp",
                ], 'alt_text' => 'A bowl'],
            ]])
            ->assertJsonPath('data.with.totals.discount_cents', 400);

        $this->assertDatabaseCount('order_items', 0);
    });

    it('takes the fewest pieces from 1 to 10 that reach the minimum', function (int $minimum, ?int $pieces) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        ProductVariant::factory()->for(Product::factory()->for($store)->active())->create(['price_cents' => 1000]);

        $data = $this->getJson("/api/vendor/coupons/example?type=fixed&amount_cents=100&min_subtotal_cents={$minimum}")
            ->assertOk()
            ->json('data');

        if ($pieces === null) {
            expect($data)->toBe(['kind' => 'below_minimum', 'min_subtotal_cents' => $minimum]);
        } else {
            expect($data['items'][0])->toMatchArray(['quantity' => $pieces, 'line_total_cents' => $pieces * 1000]);
        }
    })->with([
        'no minimum' => [0, 1],
        'one piece exactly' => [1000, 1],
        'a cent more' => [1001, 2],
        'ten pieces exactly' => [10000, 10],
        'more than ten pieces' => [10001, null],
    ]);

    it('says whether shipping is free with the discount', function (int $priceCents, string $shipping) {
        $store = actingAsSellerOf(Store::factory()->sellable()->create());
        ProductVariant::factory()->for(Product::factory()->for($store)->active())->create(['price_cents' => $priceCents]);

        $this->getJson('/api/vendor/coupons/example?type=percentage&percent_bps=1000')
            ->assertOk()
            ->assertJsonPath('data.shipping', $shipping);
    })->with([
        'charged before and after' => [1000, 'charged'],
        'free before and after' => [40000, 'free'],
    ]);

    it('says that there is no product to make a cart from', function () {
        actingAsSellerOf(Store::factory()->sellable()->create());
        ProductVariant::factory()->for(Product::factory()->active())->create();

        $this->getJson('/api/vendor/coupons/example?type=fixed&amount_cents=100')
            ->assertOk()
            ->assertExactJson(['data' => ['kind' => 'no_products']]);
    });

    it('refuses a parameter outside its rules', function (string $query, string $field) {
        actingAsSellerOf(Store::factory()->sellable()->create());

        $this->getJson('/api/vendor/coupons/example?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'no type' => ['amount_cents=100', 'type'],
        'an unknown type' => ['type=bogo', 'type'],
        'a type that is not text' => ['type[]=fixed&amount_cents=100', 'type'],
        'no value for the type' => ['type=fixed', 'amount_cents'],
        'the other type\'s value' => ['type=fixed&amount_cents=100&percent_bps=100', 'percent_bps'],
        'a value too large' => ['type=percentage&percent_bps=10001', 'percent_bps'],
        'a negative minimum' => ['type=fixed&amount_cents=100&min_subtotal_cents=-1', 'min_subtotal_cents'],
        'a coupon id that is not a number' => ['type=fixed&amount_cents=100&coupon_id=KILN10', 'coupon_id'],
    ]);
});
