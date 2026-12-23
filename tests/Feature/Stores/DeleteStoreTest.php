<?php

use App\Domain\Cart\Models\CartItem;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Coupons\Models\Coupon;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Ledger\Models\VendorLedgerEntry;
use App\Domain\Ledger\Models\VendorPayout;
use App\Domain\Newsletter\Models\NewsletterSubscriber;
use App\Domain\Orders\Models\Order;
use App\Domain\StorePages\Models\StorePage;
use App\Domain\Stores\Actions\DeleteStore;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
 * Deleting a store that was never used (US-STORE-08, FR-048): it is checked on the locked row, the
 * foreign keys take what it owns, and its images are deleted after commit.
 */

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

/**
 * A store with one of each thing that belongs to it, a shopper's cart line and two image files.
 */
function storeWithEverything(): Store
{
    $store = Store::factory()->active()->create();
    $variant = ProductVariant::factory()->for(Product::factory()->for($store))->create();
    ProductImage::factory()->create(['product_id' => $variant->product_id, 'variant_id' => $variant->id]);
    InventoryMovement::factory()->create(['variant_id' => $variant->id]);
    CartItem::factory()->create(['variant_id' => $variant->id]);
    StorePage::factory()->for($store)->create();
    Coupon::factory()->for($store)->create();
    NewsletterSubscriber::factory()->for($store)->create();
    StoreStatusChange::factory()->for($store)->create();
    Storage::disk('images')->put("stores/{$store->id}/logo_128.webp", 'x');
    Storage::disk('images')->put("products/{$store->id}/photo_400.webp", 'x');

    return $store;
}

/**
 * @return array<string, int> table => number of the store's rows in it
 */
function ownedRowCounts(Store $store): array
{
    $tables = [
        'products', 'product_variants', 'product_images', 'inventory_movements', 'cart_items',
        'store_pages', 'coupons', 'store_newsletter_subscribers', 'store_status_history',
    ];

    return collect($tables)
        ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->where('store_id', $store->id)->count()])
        ->all();
}

describe('US-STORE-08 deleting a store that was never used', function () {
    it('removes the store with everything it owns and leaves another store alone', function () {
        Queue::fake([RevalidateStorefront::class]);
        $store = storeWithEverything();
        $otherStore = storeWithEverything();

        $this->actingAs($store->owner)->deleteJson('/api/vendor/store', ['slug' => $store->slug])->assertNoContent();

        $this->assertModelMissing($store);
        $this->assertModelExists($store->owner);
        $this->assertModelExists($otherStore);
        expect(ownedRowCounts($store))->each->toBe(0);
        expect(ownedRowCounts($otherStore))->each->toBe(1);
        expect(Storage::disk('images')->allFiles())->toEqualCanonicalizing([
            "stores/{$otherStore->id}/logo_128.webp",
            "products/{$otherStore->id}/photo_400.webp",
        ]);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}");
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home');
    });

    it('frees the address, so the same seller can open a store with it again', function () {
        $owner = Store::factory()->active()->create(['slug' => 'copper-kettle'])->owner;

        $this->actingAs($owner)->deleteJson('/api/vendor/store', ['slug' => ' Copper-KETTLE '])->assertNoContent();

        $this->actingAs($owner->fresh())->postJson('/api/stores', [
            'name' => 'Copper Kettle',
            'slug' => 'copper-kettle',
            'description' => 'Pots and pans.',
        ])->assertCreated();
    });

    it('answers 409 STORE_HAS_HISTORY and changes nothing for a store with history', function (Closure $record) {
        $store = storeWithEverything();
        $record($store);
        $rowsBefore = ownedRowCounts($store);
        Queue::fake();

        $this->actingAs($store->owner)->deleteJson('/api/vendor/store', ['slug' => $store->slug])
            ->assertStatus(409)
            ->assertJsonPath('code', 'STORE_HAS_HISTORY');

        $this->assertModelExists($store);
        expect(ownedRowCounts($store))->toBe($rowsBefore);
        Storage::disk('images')->assertExists(["stores/{$store->id}/logo_128.webp", "products/{$store->id}/photo_400.webp"]);
        Queue::assertNothingPushed();
    })->with([
        // A ledger entry can't exist without an order or a payout, so it comes with its order.
        'a paid order with its ledger entry' => [fn (Store $store) => VendorLedgerEntry::factory()
            ->saleCredit(Order::factory()->paid()->for($store)->create())
            ->create()],
        'an expired order' => [fn (Store $store) => Order::factory()->expired()->for($store)->create()],
        'a payout' => [fn (Store $store) => VendorPayout::factory()->for($store)->create()],
    ]);

    it('refuses with 403 and keeps the store', function (Closure $arrange, string $code) {
        $store = Store::factory()->active()->create();
        $typedSlug = $arrange($store);
        Queue::fake();

        $this->actingAs($store->owner)->deleteJson('/api/vendor/store', ['slug' => $typedSlug])
            ->assertForbidden()
            ->assertJsonPath('code', $code);

        $this->assertModelExists($store);
        Queue::assertNothingPushed();
    })->with([
        'a suspended store' => [function (Store $store): string {
            Store::query()->whereKey($store->id)->update(['status' => StoreStatus::Suspended]);

            return $store->slug;
        }, 'STORE_NOT_WRITABLE'],
        'a demo store suspended after the middleware read it' => [function (Store $store): string {
            $store->owner->setRelation('store', $store->fresh());
            Store::query()->whereKey($store->id)->update(['status' => StoreStatus::Suspended, 'is_demo' => true]);

            return $store->slug;
        }, 'STORE_NOT_WRITABLE'],
        'a demo account, before its wrong address is looked at' => [function (Store $store): string {
            $store->owner->forceFill(['is_demo' => true])->save();

            return 'not-this-store';
        }, 'DEMO_RESTRICTED'],
        'the demo store of a normal account' => [function (Store $store): string {
            $store->update(['is_demo' => true]);

            return $store->slug;
        }, 'DEMO_RESTRICTED'],
    ]);

    it('answers 422 on slug and keeps the store when the address is not its own', function (Closure $body) {
        $store = Store::factory()->active()->create();
        $sent = $body($store);
        Queue::fake();

        $this->actingAs($store->owner)->deleteJson('/api/vendor/store', $sent)
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonValidationErrors(['slug' => "The slug must be your store's web address."]);

        $this->assertModelExists($store);
        Queue::assertNothingPushed();
    })->with([
        'no address' => [fn () => []],
        "another store's address" => [fn () => ['slug' => Store::factory()->create()->slug]],
        'not text' => [fn (Store $store) => ['slug' => [$store->slug]]],
        'a wrong address on a store with history' => [function (Store $store) {
            Order::factory()->paid()->for($store)->create();

            return ['slug' => 'not-this-store'];
        }],
    ]);

    it("answers the vendor routes' plain 403 when the seller has no store", function (Closure $seller) {
        $this->actingAs($seller())->deleteJson('/api/vendor/store', ['slug' => 'gone'])
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonPath('message', 'Only store owners can do this.');
    })->with([
        'never had one' => [fn () => User::factory()->create()],
        'another delete won after the middleware read it' => [function (): User {
            $store = Store::factory()->create(['slug' => 'gone']);
            $owner = $store->owner;
            $owner->setRelation('store', $store);
            Store::query()->whereKey($store->id)->delete();

            return $owner;
        }],
    ]);

    it('answers 401 to a signed out request', function () {
        $store = Store::factory()->create();

        $this->deleteJson('/api/vendor/store', ['slug' => $store->slug])->assertUnauthorized();

        $this->assertModelExists($store);
    });

    it('queues nothing and keeps the files when the delete is rolled back', function () {
        $store = storeWithEverything();
        Queue::fake();

        expect(fn () => DB::transaction(function () use ($store): void {
            app(DeleteStore::class)->handle($store, $store->owner, $store->slug);

            throw new RuntimeException('Rolled back.');
        }))->toThrow(RuntimeException::class, 'Rolled back.');

        $this->assertModelExists($store);
        Storage::disk('images')->assertExists("stores/{$store->id}/logo_128.webp");
        Queue::assertNothingPushed();
    });
});
