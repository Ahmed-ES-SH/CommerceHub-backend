<?php

use App\Domain\Catalog\Actions\AddProductImage;
use App\Domain\Catalog\Actions\AddVariant;
use App\Domain\Catalog\Actions\DeleteProduct;
use App\Domain\Catalog\Actions\DeleteProductImage;
use App\Domain\Catalog\Actions\RenameProductOptions;
use App\Domain\Catalog\Actions\UpdateProduct;
use App\Domain\Catalog\Actions\UpdateVariant;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Actions\AdjustProductStock;
use App\Domain\Stores\Actions\ChangeStoreStatus;
use App\Domain\Stores\Actions\RemoveStoreLogo;
use App\Domain\Stores\Actions\UpdateStoreLogo;
use App\Domain\Stores\Enums\StoreActorType;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Builds a product with one variant and returns its store with the price change to run.
 *
 * @return array{Store, Closure(): mixed}
 */
function revalidationVariantPriceChange(): array
{
    $product = Product::factory()->active()->create();
    $variant = ProductVariant::factory()->for($product)->create();

    return [$product->store, fn () => app(UpdateVariant::class)->handle($variant, $product, $product->store, ['price_cents' => 3200])];
}

/**
 * Builds a product with one variant and returns its store with the product's stock change to run.
 *
 * @return array{Store, Closure(): mixed}
 */
function revalidationProductStockChange(): array
{
    $product = Product::factory()->active()->create();
    $variant = ProductVariant::factory()->for($product)->create();
    $vendor = User::findOrFail($product->store->owner_id);

    return [$product->store, fn () => app(AdjustProductStock::class)->handle($product, $product->store, $vendor, [$variant->id => ['delta' => 3, 'on_hand_seen' => 0]], note: null)];
}

/**
 * Builds a product with one variant and returns its store with an option rename to run.
 *
 * @return array{Store, Closure(): mixed}
 */
function revalidationOptionRename(): array
{
    $product = Product::factory()->active()->create();
    ProductVariant::factory()->for($product)->create(['attributes' => ['Color' => 'Red'], 'options_signature' => 'color:red']);

    return [$product->store, fn () => app(RenameProductOptions::class)->handle($product, $product->store, [['from' => 'Color', 'to' => 'Tone']])];
}

/**
 * Builds an active store and returns it with the suspension to run.
 *
 * @return array{Store, Closure(): mixed}
 */
function revalidationStoreSuspension(): array
{
    $store = Store::factory()->sellable()->create();

    return [$store, fn () => app(ChangeStoreStatus::class)->handle($store, StoreStatus::Suspended, StoreActorType::System, reason: 'Policy review')];
}

beforeEach(function () {
    config(['commerce.image.disk' => 'images']);
    Storage::fake('images');
});

describe('US4 AC3 FR-016 NFR-TEN-5 storefront revalidation wiring', function () {
    it('revalidates only the changed store after a catalog change', function (Closure $arrange) {
        $otherStore = Store::factory()->sellable()->create();
        [$store, $change] = $arrange();
        Queue::fake();

        $change();

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}" && $job->tags === ["store:{$store->id}"]);
        Queue::assertNotPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$otherStore->id}");
    })->with([
        'variant price change' => [fn (): array => revalidationVariantPriceChange()],
        'product stock change' => [fn (): array => revalidationProductStockChange()],
        'option names renamed' => [fn (): array => revalidationOptionRename()],
        'product archived by status' => [function (): array {
            $product = Product::factory()->active()->create();

            return [$product->store, fn () => app(UpdateProduct::class)->handle($product, $product->store, ['status' => 'archived'])];
        }],
        'product deleted' => [function (): array {
            $product = Product::factory()->active()->create();

            return [$product->store, fn () => app(DeleteProduct::class)->handle($product, $product->store)];
        }],
        'variant added' => [function (): array {
            $product = Product::factory()->active()->create();
            $vendor = User::findOrFail($product->store->owner_id);

            return [$product->store, fn () => app(AddVariant::class)->handle($product, $product->store, $vendor, [
                'sku' => 'NEW-SKU-001',
                'attributes' => ['size' => 'large'],
                'price_cents' => 4500,
            ])];
        }],
        'image added' => [function (): array {
            $product = Product::factory()->active()->create();

            return [$product->store, fn () => app(AddProductImage::class)->handle($product, $product->store, UploadedFile::fake()->image('product.jpg', 900, 700), 'Product image')];
        }],
        'image deleted' => [function (): array {
            $image = ProductImage::factory()->for(Product::factory()->active())->create();
            $store = $image->product->store;

            return [$store, fn () => app(DeleteProductImage::class)->handle($image, $store)];
        }],
    ]);

    it('revalidates the changed store and the platform home after a store-level change', function (Closure $arrange) {
        $otherStore = Store::factory()->sellable()->create();
        [$store, $change] = $arrange();
        Queue::fake();

        $change();

        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$store->id}" && $job->tags === ["store:{$store->id}"]);
        Queue::assertPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === 'platform-home' && $job->tags === ['featured', 'store-directory']);
        Queue::assertNotPushed(RevalidateStorefront::class, fn (RevalidateStorefront $job): bool => $job->target === "store:{$otherStore->id}");
    })->with([
        'logo updated' => [function (): array {
            $store = Store::factory()->sellable()->create();

            return [$store, fn () => app(UpdateStoreLogo::class)->handle($store, UploadedFile::fake()->image('logo.jpg', 600, 600))];
        }],
        'logo removed' => [function (): array {
            $store = Store::factory()->sellable()->create();
            $store->update(['logo_object_key' => "stores/{$store->id}/".Str::uuid()]);

            return [$store, fn () => app(RemoveStoreLogo::class)->handle($store)];
        }],
        'active store suspended' => [fn (): array => revalidationStoreSuspension()],
    ]);

    it('does not revalidate when the surrounding transaction rolls back', function (Closure $arrange) {
        [, $change] = $arrange();
        Queue::fake();

        expect(fn () => DB::transaction(function () use ($change): void {
            $change();

            throw new RuntimeException('rollback');
        }))->toThrow(RuntimeException::class, 'rollback');

        Queue::assertNotPushed(RevalidateStorefront::class);
    })->with([
        'variant price change' => [fn (): array => revalidationVariantPriceChange()],
        'product stock change' => [fn (): array => revalidationProductStockChange()],
        'option names renamed' => [fn (): array => revalidationOptionRename()],
        'store suspension' => [fn (): array => revalidationStoreSuspension()],
    ]);
});
