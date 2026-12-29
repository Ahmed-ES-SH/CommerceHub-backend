<?php

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Actions\CancelPaidOrder;
use App\Domain\Orders\Enums\OrderActorType;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

/*
 * `GET /api/vendor/stats` (contracts/vendor.md §Stats): the sales of the last 30 days, the best sellers
 * and the products that are running out. "Now" is 2026-12-29 12:00 UTC.
 */

beforeEach(function () {
    Carbon::setTestNow('2026-12-29 12:00:00');
});

function readVendorStats(Store $store): TestResponse
{
    return test()->actingAs(User::findOrFail($store->owner_id))->getJson('/api/vendor/stats');
}

/**
 * A confirmed order of the store, paid now, with the quantity of each option.
 *
 * @param  list<array{ProductVariant, int}>  $lines
 */
function sellLines(Store $store, array $lines): void
{
    $order = Order::factory()->paid()->for($store)->create();

    foreach ($lines as [$variant, $quantity]) {
        OrderItem::factory()->for($order)->create(['variant_id' => $variant->id, 'quantity' => $quantity]);
    }
}

/**
 * An option of the product with the units on hand, told apart from its other options by `$name`.
 *
 * @param  array<string, mixed>  $attributes
 */
function optionOf(Product $product, string $name, int $onHand, array $attributes = []): ProductVariant
{
    return ProductVariant::factory()->for($product)->withStock($onHand)->create([
        'attributes' => ['color' => $name],
        'options_signature' => "color={$name}",
        ...$attributes,
    ]);
}

describe('US-STAT-01 the sales of the last 30 days', function () {
    it('counts confirmed orders paid in the last 30 days, the edge included, of this store only', function () {
        Queue::fake([RefundOrder::class]);
        $store = Store::factory()->sellable()->create();
        $other = Store::factory()->sellable()->create();

        Carbon::setTestNow(now()->subDays(30));
        $onTheEdge = payStoreOrder($store, 1000);
        Carbon::setTestNow(now()->subSecond());
        payStoreOrder($store, 2000);
        Carbon::setTestNow('2026-12-29 12:00:00');

        $recent = payStoreOrder($store, 4000);
        app(CancelPaidOrder::class)->handle(payStoreOrder($store, 8000), OrderActorType::Vendor, $store->owner_id);
        $expired = reservedOrder(['store_id' => $store->id, 'subtotal_cents' => 16000, 'grand_total_cents' => 18900]);
        deliverSessionEvent($expired, 'checkout.session.expired', 'evt_expired');
        $paidTooLate = reservedOrder(['store_id' => $store->id, 'subtotal_cents' => 32000, 'grand_total_cents' => 34900]);
        deliverSessionEvent($paidTooLate, 'checkout.session.expired', 'evt_late_expired');
        deliverPaidSession($paidTooLate, 'evt_late_paid', ['amount_total' => 34900, 'payment_intent' => 'pi_late']);
        payStoreOrder($other, 64000);

        $data = readVendorStats($store)->assertOk()->json('data');

        $productOf = fn (Order $order): int => $order->items()->sole()->variant->product_id;
        // Each order totals its subtotal + 2900.
        expect($data['revenue_cents'])->toBe(3900 + 6900)
            ->and(array_column($data['best_sellers'], 'product_id'))->toBe([$productOf($onTheEdge), $productOf($recent)]);
    });

    it('answers zero and empty lists to a store that sold nothing and runs out of nothing', function () {
        $store = Store::factory()->sellable()->create();
        optionOf(Product::factory()->for($store)->active()->create(), 'red', 6);

        readVendorStats($store)->assertOk()->assertExactJson(['data' => ['revenue_cents' => 0, 'best_sellers' => [], 'low_stock' => []]]);
    });
});

describe('US-STAT-01 the best sellers', function () {
    it('adds up the options of a product, keeps an archived one and lists at most 3, ties by product id', function () {
        $store = Store::factory()->sellable()->create();
        [$mug, $bowl, $plate, $jug] = Product::factory()->for($store)->active()->count(4)->create()->all();
        $archived = Product::factory()->for($store)->archived()->create();
        $mugRed = optionOf($mug, 'red', 9);
        $mugBlue = optionOf($mug, 'blue', 9);
        $bowlOnly = optionOf($bowl, 'white', 9);

        sellLines($store, [[$bowlOnly, 5], [$mugRed, 2]]);
        sellLines($store, [[$mugBlue, 3], [optionOf($archived, 'green', 9), 6]]);
        sellLines($store, [[optionOf($plate, 'white', 9), 1], [optionOf($jug, 'white', 9), 4]]);

        $bestSellers = readVendorStats($store)->assertOk()->json('data.best_sellers');

        expect(array_column($bestSellers, 'units_sold', 'product_id'))->toBe([$archived->id => 6, $mug->id => 5, $bowl->id => 5]);
    });

    it('shows the name and the first photo of the product as they are now', function () {
        config(['commerce.image.disk' => 'public', 'filesystems.disks.public.url' => 'https://img.test']);
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create(['name' => 'Old name']);
        sellLines($store, [[optionOf($product, 'red', 9), 2]]);
        $product->update(['name' => 'Blue mug']);
        ProductImage::factory()->for($product)->create(['sort_order' => 1]);
        $first = ProductImage::factory()->for($product)->create(['sort_order' => 0, 'alt_text' => 'A blue mug', 'width' => 800, 'height' => 600]);
        ProductImage::factory()->for($product)->create(['sort_order' => 0]);

        $data = readVendorStats($store)->assertOk()->json('data.best_sellers');

        expect($data)->toBe([[
            'product_id' => $product->id,
            'name' => 'Blue mug',
            'image' => [
                'id' => $first->id,
                'key' => $first->object_key,
                'urls' => [
                    '400' => "https://img.test/{$first->object_key}_400.webp",
                    '800' => "https://img.test/{$first->object_key}_800.webp",
                    '1600' => "https://img.test/{$first->object_key}_1600.webp",
                ],
                'width' => 800,
                'height' => 600,
                'alt_text' => 'A blue mug',
                'sort_order' => 0,
            ],
            'units_sold' => 2,
        ]]);
    });
});

describe('US-STAT-01 the products that are running out', function () {
    it('lists a product on sale while 0 to 5 units are available, reserved units taken off', function (int $onHand, int $reserved, ?int $available) {
        $store = Store::factory()->sellable()->create();
        optionOf(Product::factory()->for($store)->active()->create(), 'red', $onHand, ['reserved' => $reserved]);

        $lowStock = readVendorStats($store)->assertOk()->json('data.low_stock');

        expect(array_column($lowStock, 'available'))->toBe($available === null ? [] : [$available]);
    })->with([
        'sold out' => [0, 0, 0],
        '1 left' => [1, 0, 1],
        '5 left' => [5, 0, 5],
        '6 left' => [6, 0, null],
        'all reserved' => [4, 4, 0],
        '5 free of 7' => [7, 2, 5],
    ]);

    it('shows each product by its scarcest active option, the first by position and id between equals', function () {
        $store = Store::factory()->sellable()->create();
        [$shirt, $cap, $sock, $scarf] = Product::factory()->for($store)->active()->count(4)->create()->all();
        optionOf($shirt, 'red', 10);
        optionOf($shirt, 'green', 0);
        optionOf($shirt, 'blue', 3);
        optionOf($cap, 'late', 1, ['position' => 2]);
        optionOf($cap, 'early', 1, ['position' => 1]);
        optionOf($sock, 'lower id', 2);
        optionOf($sock, 'higher id', 2);
        optionOf($scarf, 'gone', 0, ['status' => 'archived']);
        optionOf($scarf, 'plenty', 9);

        $lowStock = readVendorStats($store)->assertOk()->json('data.low_stock');

        expect(array_map(fn (array $row): array => [$row['product_id'], $row['variant_label'], $row['available']], $lowStock))->toBe([
            [$shirt->id, 'green', 0],
            [$cap->id, 'early', 1],
            [$sock->id, 'lower id', 2],
        ]);
    });

    it('names no option when the product has one active option', function () {
        $store = Store::factory()->sellable()->create();
        $product = Product::factory()->for($store)->active()->create(['name' => 'Cap']);
        optionOf($product, 'gone', 0, ['status' => 'archived']);
        optionOf($product, 'black', 2);

        $lowStock = readVendorStats($store)->assertOk()->json('data.low_stock');

        expect($lowStock)->toBe([['product_id' => $product->id, 'name' => 'Cap', 'image' => null, 'variant_label' => null, 'available' => 2]]);
    });

    it('leaves out draft and archived products and the products of other stores', function () {
        $store = Store::factory()->sellable()->create();
        $onSale = Product::factory()->for($store)->active()->create();
        foreach ([Product::factory()->for($store), Product::factory()->for($store)->archived(), Product::factory()->active()] as $product) {
            optionOf($product->create(), 'red', 0);
        }
        optionOf($onSale, 'red', 4);

        $lowStock = readVendorStats($store)->assertOk()->json('data.low_stock');

        expect(array_column($lowStock, 'product_id'))->toBe([$onSale->id]);
    });

    it('lists at most 3, fewest units first then by product id, all of them in the list behind "See all"', function () {
        $store = Store::factory()->sellable()->create();
        [$four, $firstTwo, $secondTwo, $soldOut] = Product::factory()->for($store)->active()->count(4)->create()->all();
        optionOf($four, 'red', 4);
        optionOf($firstTwo, 'red', 2);
        optionOf($secondTwo, 'red', 2);
        // In neither stock filter of the product list: one option is sold out, the other well stocked.
        optionOf($soldOut, 'red', 0);
        optionOf($soldOut, 'blue', 20);

        $boxed = array_column(readVendorStats($store)->assertOk()->json('data.low_stock'), 'product_id');
        $listed = test()->actingAs(User::findOrFail($store->owner_id))
            ->getJson('/api/vendor/products?status=active&sort=stock')->assertOk()->json('data.*.id');

        expect($boxed)->toBe([$soldOut->id, $firstTwo->id, $secondTwo->id])
            ->and($listed)->toContain(...$boxed);
    });
});

describe('US-STAT-01 who reads the numbers', function () {
    it('lets a store that cannot sell read its own', function (string $status) {
        $store = Store::factory()->{$status}()->create();
        sellLines($store, [[optionOf(Product::factory()->for($store)->active()->create(), 'red', 1), 1]]);

        readVendorStats($store)->assertOk()->assertJsonPath('data.revenue_cents', 12900)->assertJsonCount(1, 'data.low_stock');
    })->with(['pending', 'rejected', 'suspended']);

    it('answers 401 to a guest', function () {
        $this->getJson('/api/vendor/stats')->assertUnauthorized()->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('answers 403 to a user without a store', function () {
        $this->actingAs(User::factory()->create())->getJson('/api/vendor/stats')
            ->assertForbidden()->assertJsonPath('code', 'FORBIDDEN');
    });
});

it('runs as many queries for many sales and products as for one', function () {
    $store = Store::factory()->sellable()->create();
    $sellAndRunLow = function () use ($store): void {
        $product = Product::factory()->for($store)->active()->create();
        ProductImage::factory()->for($product)->create();
        sellLines($store, [[optionOf($product, 'red', 1), 1], [optionOf($product, 'blue', 9), 1]]);
    };
    $queriesToRead = function () use ($store): int {
        $owner = User::findOrFail($store->owner_id);
        DB::flushQueryLog();
        DB::enableQueryLog();
        test()->actingAs($owner)->getJson('/api/vendor/stats')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $sellAndRunLow();
    $forOne = $queriesToRead();

    $sellAndRunLow();
    $sellAndRunLow();

    expect($queriesToRead())->toBe($forOne);
});
