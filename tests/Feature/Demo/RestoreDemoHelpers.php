<?php

use App\Domain\Demo\Actions\RestoreDemo;
use App\Domain\Identity\Models\User;
use App\Domain\Stores\Models\Store;
use App\Support\ImageProcessor;
use App\Support\Jobs\RevalidateStorefront;
use App\Support\StoredImage;
use Database\Seeders\CategorySeeder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Mockery\MockInterface;

/**
 * A fake images disk, and a stand-in for the image processing, which takes seconds for the real
 * photos: each picture gets its own name and files at the paths the real processor would write.
 */
function fakeDemoImages(): void
{
    $disk = Storage::fake(config('commerce.image.disk'));

    test()->mock(ImageProcessor::class, fn (MockInterface $processor) => $processor
        ->shouldReceive('storeProductImage')
        ->andReturnUsing(function (string $bytes, int $storeId) use ($disk): StoredImage {
            $objectKey = "products/{$storeId}/".Str::uuid();

            foreach (ImageProcessor::productImagePaths($objectKey) as $path) {
                $disk->put($path, 'photo');
            }

            return new StoredImage($objectKey, 1600, 1200);
        }));
}

/**
 * The categories the demo needs, a fake images disk and no calls to the frontend.
 */
function prepareDemo(): void
{
    Queue::fake([RevalidateStorefront::class]);
    test()->seed(CategorySeeder::class);
    fakeDemoImages();
}

/**
 * @return Store the demo store
 */
function restoreDemo(): Store
{
    app(RestoreDemo::class)->handle();

    return Store::query()->where('slug', 'demo-store')->sole();
}

/**
 * Signs in as one of the three demo logins.
 */
function actingAsDemo(string $role): User
{
    $user = User::query()->where('email', "{$role}@commercehub.test")->sole();
    Sanctum::actingAs($user);

    return $user;
}

/**
 * Every image file the demo store's products point to.
 *
 * @return list<string>
 */
function demoPhotoFiles(Store $store): array
{
    return DB::table('product_images')->where('store_id', $store->id)->pluck('object_key')
        ->flatMap(fn (string $objectKey): array => ImageProcessor::productImagePaths($objectKey))
        ->all();
}

/**
 * A row without what differs from one restore to the next: ids, order numbers, file names, times and
 * password hashes. The page's draft version only counts up.
 *
 * @return array<string, mixed>
 */
function comparableRow(object $row): array
{
    return collect((array) $row)
        ->reject(fn (mixed $value, string $column): bool => preg_match('/(^|_)id$|_at$|_until$|^number$|^object_key$|^password$|^draft_version$/', $column) === 1)
        ->all();
}

/**
 * The rows a query finds, comparable and in an order that does not depend on ids.
 *
 * @return list<array<string, mixed>>
 */
function comparableRows(Builder $query): array
{
    return $query->get()->map(comparableRow(...))->sortBy(fn (array $row): string => json_encode($row))->values()->all();
}

/**
 * The page's sections without their ids, with the picked products named by slug.
 *
 * @return list<array<string, mixed>>
 */
function comparableSections(?string $sections): array
{
    return array_map(function (array $section): array {
        if (isset($section['props']['product_ids'])) {
            $section['props']['product_ids'] = array_map(
                fn (int $id): ?string => DB::table('products')->where('id', $id)->value('slug'),
                $section['props']['product_ids'],
            );
        }

        return Arr::except($section, 'id');
    }, json_decode($sections ?? '[]', true));
}

/**
 * Everything of the demo as the database holds it, each order, product and coupon with what belongs
 * to it, so that two restores can be compared.
 *
 * @return array<string, mixed>
 */
function demoSnapshot(): array
{
    $store = DB::table('stores')->where('slug', 'demo-store')->sole();
    $ofStore = fn (string $table): Builder => DB::table($table)->where('store_id', $store->id);
    $logins = DB::table('users')->whereNotNull('demo_role')->pluck('id');
    $page = $ofStore('store_pages')->sole();

    return [
        'people' => comparableRows(DB::table('users')->where('is_demo', true)),
        'carts' => [
            DB::table('cart_items')->whereIn('user_id', $logins)->count(),
            DB::table('cart_merges')->whereIn('user_id', $logins)->count(),
        ],
        'store' => comparableRow($store),
        'history' => comparableRows($ofStore('store_status_history')),
        'page' => [
            ...comparableRow($page),
            'draft_sections' => comparableSections($page->draft_sections),
            'published_sections' => comparableSections($page->published_sections),
        ],
        'products' => $ofStore('products')->orderBy('slug')->get()->map(fn (object $product): array => [
            ...comparableRow($product),
            'category' => DB::table('categories')->where('id', $product->category_id)->value('slug'),
            'images' => comparableRows(DB::table('product_images')->where('product_id', $product->id)),
            'variants' => DB::table('product_variants')->where('product_id', $product->id)->orderBy('sku')->get()
                ->map(fn (object $variant): array => [
                    ...comparableRow($variant),
                    'movements' => comparableRows(DB::table('inventory_movements')->where('variant_id', $variant->id)),
                ])->all(),
        ])->all(),
        'coupons' => comparableRows($ofStore('coupons')),
        'subscribers' => comparableRows($ofStore('store_newsletter_subscribers')),
        'orders' => $ofStore('orders')->orderBy('id')->get()->map(fn (object $order): array => [
            ...comparableRow($order),
            'buyer' => DB::table('users')->where('id', $order->user_id)->value('email'),
            'items' => comparableRows(DB::table('order_items')->where('order_id', $order->id)),
            'changes' => comparableRows(DB::table('order_status_history')->where('order_id', $order->id)),
            'ledger' => comparableRows(DB::table('vendor_ledger_entries')->where('order_id', $order->id)),
        ])->all(),
        'payouts' => comparableRows($ofStore('vendor_payouts')),
        'payout entries' => comparableRows($ofStore('vendor_ledger_entries')->whereNotNull('payout_id')),
    ];
}
