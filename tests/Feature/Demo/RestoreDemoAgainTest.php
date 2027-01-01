<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Cart\Models\CartMerge;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Payments\Jobs\RefundOrder;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Database\QueryException;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/RestoreDemoHelpers.php';

/*
 * Restoring a demo that was used (US-DEMO-02): it comes back as it was after seeding, nobody else's
 * data is touched, and a restore that can't finish changes nothing.
 */

/**
 * Changes the demo store in every way its seller can, through the API, and then as the admin, the
 * demo customer and a visitor can.
 */
function useTheDemo(Store $store): void
{
    $products = $store->products()->with('variants')->orderBy('id')->get()->keyBy('slug');
    $mug = $products['hand-pinched-stoneware-mug'];
    $mugVariant = $mug->variants->sole();
    $openOrder = $store->orders()->where('fulfillment_status', 'unfulfilled')->where('status', 'confirmed')->firstOrFail();
    $couponId = $store->coupons()->where('code', 'WEEKEND5')->value('id');
    Queue::fake([RevalidateStorefront::class, RefundOrder::class]);

    actingAsDemo('vendor');
    test()->patchJson("/api/vendor/products/{$mug->id}", ['name' => 'Renamed', 'description' => 'Changed', 'status' => 'draft'])->assertOk();
    test()->patchJson("/api/vendor/products/{$mug->id}/variants/{$mugVariant->id}", ['price_cents' => 1])->assertOk();
    test()->postJson("/api/vendor/variants/{$mugVariant->id}/stock-adjustments", ['delta' => 5, 'note' => 'Found more'])->assertSuccessful();
    // The one product no order holds, so it may be deleted.
    test()->deleteJson("/api/vendor/products/{$products['hand-built-clay-vase']->id}")->assertSuccessful();
    test()->postJson('/api/vendor/products', [
        'name' => 'Added by a visitor',
        'category_id' => $mug->category_id,
        'status' => 'active',
        'variants' => [['sku' => 'VISITOR-1', 'attributes' => [], 'price_cents' => 900, 'on_hand' => 4]],
    ])->assertSuccessful();
    test()->deleteJson("/api/vendor/coupons/{$couponId}")->assertSuccessful();
    test()->patchJson('/api/vendor/store', ['name' => 'Visitor shop', 'description' => 'Changed', 'theme' => ['primary_color' => '#111111', 'font' => 'silkscreen']])->assertOk();
    $version = test()->putJson('/api/vendor/page/draft', [
        'draft_version_seen' => $store->page->draft_version,
        'sections' => [pageSection('banner', ['text' => 'Closed on Friday'])],
    ])->assertOk()->json('data.draft_version');
    test()->postJson('/api/vendor/page/publish', ['draft_version_seen' => $version])->assertOk();
    test()->postJson("/api/vendor/orders/{$openOrder->number}/fulfillment", ['to' => 'processing'])->assertOk();

    $customer = actingAsDemo('customer');
    test()->patchJson('/api/me', ['name' => 'Someone else', 'locale' => 'ar'])->assertOk();
    CartItem::factory()->for($customer)->create(['variant_id' => $mugVariant->id, 'quantity' => 1]);
    CartMerge::factory()->for($customer)->create();
    test()->postJson('/api/stores/demo-store/newsletter', ['email' => 'visitor@example.com', 'consent' => true])->assertSuccessful();
    $store->newsletterSubscribers()->orderBy('id')->firstOrFail()->update(['unsubscribed_at' => now()]);

    // A real shopper's order in the demo store goes with the store's other orders.
    $theirs = Order::factory()->paid()->create(['store_id' => $store->id]);
    OrderItem::factory()->for($theirs)->create(['variant_id' => $mugVariant->id]);

    suspendStore($store->refresh());
}

/**
 * A real seller's store with a product, a photo file, an order, money, a coupon and a subscriber.
 */
function realStore(): Store
{
    $store = Store::factory()->sellable()->create();
    $variant = ProductVariant::factory()->for(Product::factory()->for($store)->active())->withStock(4)->create();
    $objectKey = "products/{$store->id}/".Str::uuid();
    $variant->product->images()->create(['store_id' => $store->id, 'object_key' => $objectKey, 'alt_text' => 'Real', 'width' => 400, 'height' => 300, 'sort_order' => 1]);

    foreach (ImageProcessor::productImagePaths($objectKey) as $path) {
        Storage::disk(config('commerce.image.disk'))->put($path, 'real');
    }

    $coupon = Coupon::factory()->for($store)->create(['used_count' => 1]);
    $order = orderWithCoupon($coupon);
    OrderItem::factory()->for($order)->create(['variant_id' => $variant->id]);
    VendorLedgerEntry::factory()->create(['store_id' => $store->id, 'order_id' => $order->id]);
    VendorPayout::factory()->create(['store_id' => $store->id]);
    NewsletterSubscriber::factory()->for($store)->create();

    return $store;
}

/**
 * @return array<string, list<array<string, mixed>>> every row of the store, ids and times included
 */
function rowsOf(Store $store): array
{
    $tables = ['products', 'product_variants', 'product_images', 'coupons', 'orders', 'order_items', 'vendor_ledger_entries', 'vendor_payouts', 'store_newsletter_subscribers', 'store_status_history', 'store_pages'];

    return collect($tables)->mapWithKeys(fn (string $table): array => [
        $table => DB::table($table)->where('store_id', $store->id)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(),
    ])->put('stores', [(array) DB::table('stores')->find($store->id)])->all();
}

describe('US-DEMO-02 restoring a used demo', function () {
    beforeEach(fn () => prepareDemo());

    it('brings the seeded state back after every kind of change, twice in a row', function () {
        $store = restoreDemo();
        $seeded = demoSnapshot();

        useTheDemo($store);
        expect(demoSnapshot())->not->toBe($seeded);

        restoreDemo();
        expect(demoSnapshot())->toBe($seeded);
        restoreDemo();
        expect(demoSnapshot())->toBe($seeded);
        $this->postJson('/api/auth/login', ['email' => 'customer@commercehub.test', 'password' => 'demo-customer-1'])->assertOk();
    });

    it('keeps the ids of the store and the accounts', function () {
        $store = restoreDemo();
        $ids = User::query()->where('is_demo', true)->orderBy('email')->pluck('id', 'email')->all();

        $again = restoreDemo();

        expect($again->id)->toBe($store->id)
            ->and(User::query()->where('is_demo', true)->orderBy('email')->pluck('id', 'email')->all())->toBe($ids);
    });

    it('reopens a store that was rejected', function () {
        $store = restoreDemo();
        $store->forceFill(['status' => 'rejected', 'rejection_reason' => 'Not allowed'])->save();

        restoreDemo();

        expect($store->refresh()->status->value)->toBe('active')
            ->and($store->rejection_reason)->toBeNull();
    });

    it('replaces the old photos and logo, and refreshes the store page and home', function () {
        $store = restoreDemo();
        $logo = "stores/{$store->id}/".Str::uuid();
        $disk = Storage::disk(config('commerce.image.disk'));

        foreach (ImageProcessor::logoPaths($logo) as $path) {
            $disk->put($path, 'logo');
        }

        $store->update(['logo_object_key' => $logo]);
        $oldPhotos = demoPhotoFiles($store);
        Queue::fake([RevalidateStorefront::class]);

        restoreDemo();

        $disk->assertMissing([...$oldPhotos, ...ImageProcessor::logoPaths($logo)]);
        $disk->assertExists(demoPhotoFiles($store));
        expect($store->refresh()->logo_object_key)->toBeNull();
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home');
    });

    it('touches nothing of a real seller or of a store the demo customer opened', function () {
        $real = realStore();
        $store = restoreDemo();
        $customers = Store::factory()->active()->for(actingAsDemo('customer'), 'owner')->create();
        Product::factory()->for($customers)->active()->create();
        $before = [rowsOf($real), rowsOf($customers)];
        $realFiles = demoPhotoFiles($real);

        restoreDemo();

        expect([rowsOf($real), rowsOf($customers)])->toBe($before);
        Storage::disk(config('commerce.image.disk'))->assertExists($realFiles);
    });
});

describe('US-DEMO-02 a restore that cannot finish', function () {
    beforeEach(fn () => prepareDemo());

    it('stops before writing anything when a category is missing', function () {
        $store = restoreDemo();
        Category::query()->where('slug', 'teaware')->update(['slug' => 'teaware-renamed']);
        $before = [demoSnapshot(), rowsOf($store), Storage::disk(config('commerce.image.disk'))->allFiles()];

        expect(fn () => restoreDemo())->toThrow(RuntimeException::class, 'teaware');

        expect([demoSnapshot(), rowsOf($store), Storage::disk(config('commerce.image.disk'))->allFiles()])->toBe($before);
    });

    it('never takes over a real account with a sample buyer\'s or login\'s address', function (string $email) {
        $person = User::factory()->create(['email' => $email, 'name' => 'A real person']);

        expect(fn () => restoreDemo())->toThrow(RuntimeException::class, $email);

        expect(User::query()->sole()->only(['id', 'name', 'is_demo']))->toBe(['id' => $person->id, 'name' => 'A real person', 'is_demo' => false])
            ->and(Store::query()->count())->toBe(0)
            ->and(Storage::disk(config('commerce.image.disk'))->allFiles())->toBe([]);
    })->with(['a buyer' => ['mona.hassan@example.com'], 'a login' => ['admin@commercehub.test']]);

    it('refuses when another store took the demo address', function () {
        $taken = Store::factory()->active()->create(['slug' => 'demo-store']);
        $before = rowsOf($taken);

        expect(fn () => restoreDemo())->toThrow(RuntimeException::class, 'demo-store');

        expect(rowsOf($taken))->toBe($before)
            ->and(User::query()->count())->toBe(1)
            ->and(Storage::disk(config('commerce.image.disk'))->allFiles())->toBe([]);
    });

    it('keeps the old data and leaves no new files when writing fails', function () {
        $store = restoreDemo();
        useTheDemo($store);
        $disk = Storage::disk(config('commerce.image.disk'));
        $before = [rowsOf($store), $disk->allFiles()];
        // The database refuses the payout, which the restore writes last.
        DB::statement('ALTER TABLE vendor_payouts ADD CONSTRAINT no_new_payouts CHECK (amount_cents < 0) NOT VALID');

        expect(fn () => restoreDemo())->toThrow(QueryException::class, 'no_new_payouts');

        expect([rowsOf($store), $disk->allFiles()])->toBe($before);
    });

    it('never empties a store that is not marked as a demo store', function () {
        $store = restoreDemo();
        $store->forceFill(['is_demo' => false])->save();
        $before = rowsOf($store);

        expect(fn () => restoreDemo())->toThrow(LogicException::class, 'not a demo store');

        expect(rowsOf($store))->toBe($before);
    });

    it('keeps the new photos when work after the commit fails', function () {
        $store = restoreDemo();
        $oldPhotos = demoPhotoFiles($store);
        Event::listen(JobProcessing::class, fn () => throw new RuntimeException('The queue is down.'));

        expect(fn () => restoreDemo())->toThrow(RuntimeException::class, 'The queue is down.');

        $newPhotos = demoPhotoFiles($store);
        expect(array_intersect($newPhotos, $oldPhotos))->toBe([]);
        Storage::disk(config('commerce.image.disk'))->assertExists($newPhotos);
    });
});
