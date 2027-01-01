<?php

use App\Domain\Checkout\Actions\ComputeOrderTotals;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Orders\Enums\FulfillmentStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/RestoreDemoHelpers.php';

/**
 * The history row checkout writes first. The tests' real orders are made without it.
 */
const PlacedByCheckout = 'status >pending_payment customer ';

/*
 * What the demo shows after a restore (US-DEMO-02): a store that sells, with orders and money that
 * add up the way the real flow would have left them.
 */

/**
 * What an order's history, stock movements and ledger entries say happened, without when and to whom.
 *
 * @return array{history: list<string>, movements: list<string>, ledger: list<string>}
 */
function lifeOf(Order $order): array
{
    $order->refresh();

    return [
        'history' => $order->statusChanges()->orderBy('id')->get()->map(
            fn ($change): string => "{$change->axis->value} {$change->from_value}>{$change->to_value} {$change->actor_type->value} {$change->reason?->value}",
        )->all(),
        // One product each or several: the kinds of movement and who made them, in order.
        'movements' => InventoryMovement::query()->where('order_id', $order->id)->orderBy('id')->get()
            ->map(fn (InventoryMovement $movement): string => "{$movement->type->value} {$movement->actor_type->value}")
            ->unique()->values()->all(),
        'ledger' => $order->ledgerEntries()->orderBy('id')->get()->map(fn ($entry): string => $entry->type->value)->all(),
    ];
}

function sampleOrder(Store $store, string $status, string $fulfillment = 'unfulfilled'): Order
{
    return $store->orders()->where('status', $status)->where('fulfillment_status', $fulfillment)->orderBy('id')->firstOrFail();
}

describe('US-DEMO-02 the demo store after a restore', function () {
    beforeEach(function () {
        prepareDemo();
        $this->store = restoreDemo();
    });

    it('sells eight products with photos, one low on stock and one sold out', function () {
        $this->getJson('/api/stores/demo-store')
            ->assertOk()
            ->assertJsonPath('data.store.product_count', 8)
            ->assertJsonPath('data.page.sections.*.type', ['hero', 'featured_products', 'text_image', 'product_grid', 'newsletter_cta']);
        $this->getJson('/api/stores/demo-store/products/hand-knit-wool-beanie')
            ->assertOk()
            ->assertJsonCount(2, 'data.images')
            ->assertJsonCount(2, 'data.variants')
            ->assertJsonPath('data.images.0.alt_text', 'A light grey knitted beanie lying on pale wood');

        actingAsDemo('vendor');
        $products = collect($this->getJson('/api/vendor/products?per_page=50')->assertOk()->json('data'));

        expect($products->pluck('on_hand', 'slug')->all())->toEqual([
            'hand-knit-wool-beanie' => 20,
            'speckled-pasta-bowls' => 18,
            'hand-pinched-stoneware-mug' => 24,
            'red-clay-teapot' => 3,
            'hand-built-clay-vase' => 21,
            'zebra-haworthia' => 18,
            'spiral-sketchbook' => 34,
            'colored-pencils-set-of-12' => 0,
        ])
            ->and($products->where('low_stock', true)->pluck('slug')->all())->toBe(['red-clay-teapot'])
            ->and($products->where('sold_out', true)->pluck('slug')->all())->toBe(['colored-pencils-set-of-12'])
            ->and($products->pluck('image'))->each->not->toBeNull()
            ->and($products->pluck('category_id')->unique())->toHaveCount(8);
    });

    it('gives the seller orders in every step, money and coupons', function () {
        actingAsDemo('vendor');

        $orders = collect($this->getJson('/api/vendor/orders?per_page=50')->assertOk()->json('data'));
        expect($orders->countBy(fn (array $order): string => "{$order['status']} {$order['fulfillment_status']}")->all())->toEqual([
            'confirmed delivered' => 8,
            'confirmed shipped' => 1,
            'confirmed processing' => 1,
            'confirmed unfulfilled' => 2,
            'cancelled unfulfilled' => 1,
            'expired unfulfilled' => 1,
        ]);

        $balance = $this->getJson('/api/vendor/balance')->assertOk()->json('data');
        expect($balance['available_cents'])->toBeGreaterThan(0)
            ->and($balance['pending_cents'])->toBeGreaterThan(0)
            ->and($balance['totals']['payouts_count'])->toBe(1)
            ->and($balance['owed_refunds'])->toBe([]);

        $this->getJson('/api/vendor/coupons')->assertOk()->assertJsonPath('data.*.status', ['expired', 'scheduled', 'active']);
        expect($this->getJson('/api/vendor/stats')->assertOk()->json('data.revenue_cents'))->toBeGreaterThan(0);
    });

    it('lets the demo customer see a delivered order and cancel the other one', function () {
        Queue::fake([RefundOrder::class]);
        actingAsDemo('customer');
        $orders = collect($this->getJson('/api/orders')->assertOk()->json('data'));

        expect($orders->pluck('fulfillment_status')->all())->toBe(['unfulfilled', 'delivered']);

        $this->postJson("/api/orders/{$orders->first()['number']}/cancel")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');
        Queue::assertPushed(RefundOrder::class);
    });

    it('has one product waiting for the demo admin to feature it', function () {
        actingAsDemo('admin');

        $this->getJson('/api/admin/featured')
            ->assertOk()
            ->assertJsonPath('data.nominated.*.name', ['Hand-built clay vase'])
            ->assertJsonPath('data.featured', []);
    });

    it('has a page and a theme that the seller can save again unchanged', function () {
        actingAsDemo('vendor');
        $page = $this->getJson('/api/vendor/page')->assertOk()->json('data');

        $saved = $this->putJson('/api/vendor/page/draft', [
            'draft_version_seen' => $page['draft_version'],
            'sections' => $page['draft_sections'],
        ])->assertOk();
        $this->postJson('/api/vendor/page/publish', ['draft_version_seen' => $saved->json('data.draft_version')])->assertOk();
        $this->patchJson('/api/vendor/store', [
            'name' => $this->store->name,
            'description' => $this->store->description,
            'theme' => $this->store->theme,
        ])->assertOk();
    });

    it('keeps each option\'s stock equal to the sum of its movements, in the order of their times', function () {
        foreach ($this->store->products()->with('variants')->get()->flatMap->variants as $variant) {
            $onHand = 0;
            $reserved = 0;
            $previousAt = null;

            foreach (InventoryMovement::query()->where('variant_id', $variant->id)->orderBy('id')->get() as $movement) {
                $onHand += $movement->on_hand_delta;
                $reserved += $movement->reserved_delta;

                expect([$movement->on_hand_after, $movement->reserved_after])->toBe([$onHand, $reserved], $variant->sku);
                expect($previousAt === null || $movement->created_at->gte($previousAt))->toBeTrue($variant->sku);
                $previousAt = $movement->created_at;
            }

            expect([$variant->on_hand, $variant->reserved])->toBe([$onHand, 0], $variant->sku)
                ->and($reserved)->toBe(0, $variant->sku);
        }
    });

    it('computes each order like checkout and credits the ledger with its payments', function () {
        $holdDays = config('commerce.vendor_funds_hold_days');

        foreach ($this->store->orders()->with('items', 'coupon')->get() as $order) {
            $totals = app(ComputeOrderTotals::class)->handle((int) $order->items->sum('line_total_cents'), $order->coupon?->discount());
            $credits = $order->ledgerEntries()->where('type', 'sale_credit')->get();

            expect([$order->subtotal_cents, $order->discount_cents, $order->shipping_cents, $order->tax_cents, $order->grand_total_cents, $order->platform_fee_cents])
                ->toBe([$totals->subtotalCents, $totals->discountCents, $totals->shippingCents, $totals->taxCents, $totals->grandTotalCents, $totals->platformFeeCents])
                ->and($order->stripe_checkout_session_id)->toBeNull()
                ->and($order->stripe_payment_intent_id)->toBeNull()
                ->and($credits)->toHaveCount($order->paid_at === null ? 0 : 1);

            if ($order->paid_at !== null) {
                expect($credits->sole()->amount_cents)->toBe($order->grand_total_cents - $order->platform_fee_cents)
                    ->and($credits->sole()->available_at->toDateTimeString())
                    ->toBe($order->paid_at->addDays($holdDays)->toDateTimeString());
            }

            if ($order->status->value === 'cancelled') {
                expect((int) $order->ledgerEntries()->sum('amount_cents'))->toBe(0);
            }
        }

        $payout = $this->store->payouts()->sole();
        $availableThen = $this->store->ledgerEntries()->whereNull('payout_id')->where('available_at', '<=', $payout->paid_at);

        expect($payout->amount_cents)->toBe((int) $availableThen->sum('amount_cents'))
            ->and($payout->ledgerEntry->amount_cents)->toBe(-$payout->amount_cents);
    });

    it('counts the coupon uses and gives one order free shipping', function () {
        $coupon = Coupon::query()->where('store_id', $this->store->id)->where('code', 'WELCOME10')->sole();

        expectCouponUses($coupon, 2);
        expect($this->store->orders()->where('coupon_id', $coupon->id)->distinct()->count('user_id'))->toBe(2)
            ->and($this->store->orders()->where('shipping_cents', 0)->count())->toBe(1);
    });

    it('dates the orders over the last 40 days, numbered in the order they were placed', function () {
        $orders = $this->store->orders()->orderBy('id')->get();
        $dates = $orders->pluck('created_at')->map->getTimestamp()->all();

        expect($orders)->toHaveCount(14)
            ->and($dates)->toBe(collect($dates)->sort()->values()->all())
            ->and($orders->first()->created_at->gte(now()->subDays(40)))->toBeTrue()
            ->and($orders->pluck('number')->all())->toBe($orders->pluck('number')->sort()->values()->all());

        foreach ($orders as $order) {
            $times = $order->statusChanges()->orderBy('id')->pluck('created_at')->map->getTimestamp()->all();

            expect($times)->toBe(collect($times)->sort()->values()->all())
                ->and($times[0])->toBe($order->created_at->getTimestamp())
                ->and(end($times))->toBe($order->updated_at->getTimestamp())
                ->and($order->updated_at->isPast())->toBeTrue();
        }
    });

    it('records a delivered order like a real one', function () {
        $real = lifeOf(advanceDelivery(paidOrder(), FulfillmentStatus::Delivered));
        $sample = lifeOf(sampleOrder($this->store, 'confirmed', 'delivered'));

        expect($sample['history'][0])->toBe(PlacedByCheckout)
            ->and(array_slice($sample['history'], 1))->toBe($real['history'])
            ->and($sample['movements'])->toBe($real['movements'])
            ->and($sample['ledger'])->toBe($real['ledger']);
    });

    it('records a cancelled and refunded order like a real one', function () {
        Queue::fake([RefundOrder::class]);
        $real = paidOrder();
        Sanctum::actingAs($real->user);
        $this->postJson("/api/orders/{$real->number}/cancel")->assertOk();

        $sample = lifeOf(sampleOrder($this->store, 'cancelled'));

        // The real order still waits for Stripe's word that the money went back.
        expect($sample['history'][0])->toBe(PlacedByCheckout)
            ->and(array_slice($sample['history'], 1, -1))->toBe(lifeOf($real)['history'])
            ->and(end($sample['history']))->toBe('payment_status refund_pending>refunded stripe ')
            ->and($sample['movements'])->toBe(lifeOf($real)['movements'])
            ->and($sample['ledger'])->toBe(lifeOf($real)['ledger']);
    });

    it('records an expired order like a real one', function () {
        $real = reservedOrder();
        deliverSessionEvent($real, 'checkout.session.expired');
        $sample = lifeOf(sampleOrder($this->store, 'expired'));
        $realLife = lifeOf($real);

        expect($sample['history'][0])->toBe(PlacedByCheckout)
            ->and(array_slice($sample['history'], 1))->toBe($realLife['history'])
            ->and($sample['movements'])->toBe($realLife['movements'])
            ->and($sample['ledger'])->toBe([]);
    });
});

describe('US-DEMO-02 the sample photos', function () {
    it('are real pictures that the shop can process', function () {
        $this->seed(CategorySeeder::class);
        $disk = Storage::fake(config('commerce.image.disk'));

        $store = restoreDemo();
        $files = demoPhotoFiles($store);

        expect($files)->toHaveCount(9 * count(ImageProcessor::productImagePaths('any')));
        $disk->assertExists($files);
        expect(User::query()->where('is_demo', true)->count())->toBe(9);
    });
});
