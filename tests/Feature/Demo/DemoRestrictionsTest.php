<?php

use App\Domain\Catalog\Enums\FeaturedStatus;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductImage;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Enums\DemoRole;
use App\Domain\Identity\Models\User;
use App\Domain\Orders\Models\Order;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Domain\Stores\Models\StoreStatusChange;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

/*
 * Anyone can sign in as the three demo logins. The demo admin may look at everything and change
 * nothing but its cart; the demo customer and seller are limited in a few places. That a real admin
 * still can manage categories and stores is covered by AdminCategoryTest and AdminStoreReviewTest.
 */

function demoAdmin(): User
{
    return User::factory()->platformAdmin()->demo(DemoRole::Admin)->create();
}

/**
 * A sellable store of the seller, with a logo and one product that has a photo.
 *
 * @return array{Product, ProductImage}
 */
function shopOf(User $seller): array
{
    $store = Store::factory()->sellable()->for($seller, 'owner')->create();
    $store->update(['logo_object_key' => "stores/{$store->id}/".Str::uuid()]);
    $product = Product::factory()->for($store)->active()->create();

    return [$product, ProductImage::factory()->for($product)->create()];
}

/**
 * Everything that the changes refused to demo logins would change.
 *
 * @return array<string, mixed>
 */
function shopState(): array
{
    return [
        'stores' => Store::query()->orderBy('id')->pluck('logo_object_key', 'id')->all(),
        'photos' => ProductImage::query()->orderBy('id')->pluck('object_key')->all(),
        'featuring' => Product::query()->orderBy('id')->pluck('featured_status')->all(),
        'files' => Storage::disk('images')->allFiles(),
    ];
}

dataset('changes refused to the demo customer and seller', [
    'open a store' => [false, fn () => ['POST', '/api/stores', ['name' => 'Ada Shop', 'slug' => 'ada-shop', 'description' => 'A shop of Ada.']]],
    'add a logo' => [true, fn () => ['POST', '/api/vendor/store/logo', ['logo' => UploadedFile::fake()->image('logo.png', 300, 200)]]],
    'remove the logo' => [true, fn () => ['DELETE', '/api/vendor/store/logo', []]],
    'add a photo' => [true, fn (Product $product) => ['POST', "/api/vendor/products/{$product->id}/images", ['image' => UploadedFile::fake()->image('photo.jpg', 600, 400)]]],
    'delete a photo' => [true, fn (Product $product, ProductImage $photo) => ['DELETE', "/api/vendor/products/{$product->id}/images/{$photo->id}", []]],
    'request featuring' => [true, fn (Product $product) => ['POST', "/api/vendor/products/{$product->id}/featured-nomination", []]],
]);

describe('US-DEMO-02 AC1 FR-ID-3 the demo admin is read-only', function () {
    it('refuses to create a category', function () {
        $this->actingAs(demoAdmin())
            ->postJson('/api/admin/categories', ['name' => 'Apparel', 'name_ar' => 'ملابس', 'slug' => 'apparel'])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect(Category::query()->count())->toBe(0);
    });

    it('refuses to update a category', function () {
        $category = Category::factory()->create(['name' => 'Apparel']);

        $this->actingAs(demoAdmin())
            ->patchJson("/api/admin/categories/{$category->id}", ['name' => 'Clothing'])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect($category->fresh()->name)->toBe('Apparel');
    });

    it('refuses to delete a category', function () {
        $category = Category::factory()->create();

        $this->actingAs(demoAdmin())
            ->deleteJson("/api/admin/categories/{$category->id}")
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        $this->assertModelExists($category);
    });

    it('refuses to decide on a waiting store', function (string $action, array $payload) {
        $store = Store::factory()->pending()->create();

        $this->actingAs(demoAdmin())
            ->postJson("/api/admin/stores/{$store->id}/{$action}", [
                ...$payload,
                'updated_at' => $store->updated_at->toIso8601String(),
            ])
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect($store->fresh()->status)->toBe(StoreStatus::Pending)
            ->and(StoreStatusChange::query()->count())->toBe(0);
    })->with([
        'approve' => ['approve', []],
        'reject' => ['reject', ['reason' => 'Incomplete details']],
    ]);

    it('refuses a change before looking up the record it names', function () {
        $this->actingAs(demoAdmin())
            ->postJson('/api/admin/stores/999999/approve')
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');
    });

    it('still lets the demo admin read', function () {
        $this->actingAs(demoAdmin())->getJson('/api/admin/categories')->assertOk();
    });

    it('gives a demo login that is not an admin the plain 403', function () {
        $this->actingAs(User::factory()->demo(DemoRole::Vendor)->create())
            ->postJson('/api/admin/categories')
            ->assertForbidden()
            ->assertJsonPath('code', 'FORBIDDEN');
    });

    it('gives a guest 401', function () {
        $this->postJson('/api/admin/categories')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHENTICATED');
    });

    it('refuses every signed-in change but its cart and signing out', function () {
        Sanctum::actingAs(demoAdmin());

        $notRefused = collect(Route::getRoutes()->getRoutes())
            ->filter(fn (RegisteredRoute $route) => in_array('auth:sanctum', $route->gatherMiddleware(), true) && $route->methods()[0] !== 'GET')
            // Decoded here, because signing out answers without a body.
            ->reject(fn (RegisteredRoute $route) => (json_decode($this->json($route->methods()[0], preg_replace('/\{\w+\}/', '1', $route->uri()))->getContent(), true)['code'] ?? null) === 'DEMO_READ_ONLY')
            ->map(fn (RegisteredRoute $route) => $route->getName())
            ->values()
            ->all();

        expect($notRefused)->toEqualCanonicalizing(['auth.logout', 'cart.merge', 'cart.items.update', 'cart.items.destroy']);
    });

    it('lets the demo admin sign in with a guest cart and sign out', function () {
        $admin = demoAdmin();
        $variant = ProductVariant::factory()->for(Product::factory()->for(Store::factory()->sellable())->active())->withStock(5)->create();
        $token = $this->postJson('/api/auth/login', ['email' => $admin->email, 'password' => 'password'])->assertOk()->json('data.token');

        withDeviceToken($token)
            ->postJson('/api/cart/merge', ['items' => [['variant_id' => $variant->id, 'quantity' => 2]]])
            ->assertOk()
            ->assertJsonPath('data.stores.0.items.0.quantity', 2);
        withDeviceToken($token)->postJson('/api/auth/logout')->assertNoContent();

        expect($admin->tokens()->count())->toBe(0);
    });
});

describe('US-DEMO-03 what the demo admin cannot change outside the admin pages', function () {
    dataset('changes outside the admin pages', [
        'its name' => [fn () => ['PATCH', '/api/me', ['name' => 'Renamed']]],
        'open a store' => [fn () => ['POST', '/api/stores', ['name' => 'Ada Shop', 'slug' => 'ada-shop', 'description' => 'A shop of Ada.']]],
        'start a checkout' => [function (User $admin) {
            $store = Store::factory()->sellable()->create();
            variantInCartOf($admin, $store, stock: 10, quantity: 1);
            fakeStripeSessions();

            return ['POST', "/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()]];
        }],
    ]);

    it('refuses the demo admin and changes nothing', function (Closure $change) {
        $admin = demoAdmin();
        [$method, $uri, $payload] = $change($admin);
        $state = fn () => [$admin->fresh()->name, Store::query()->count(), Order::query()->count()];
        $before = $state();

        $this->actingAs($admin)->json($method, $uri, $payload)
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_READ_ONLY');

        expect($state())->toBe($before);
    })->with('changes outside the admin pages');

    it('lets a real admin make the same change', function (Closure $change) {
        $admin = User::factory()->platformAdmin()->create();
        [$method, $uri, $payload] = $change($admin);

        $this->actingAs($admin)->json($method, $uri, $payload)->assertSuccessful();
    })->with('changes outside the admin pages');
});

describe('US-DEMO-03 what the demo customer and seller cannot change', function () {
    beforeEach(function () {
        config(['commerce.image.disk' => 'images']);
        Storage::fake('images');
    });

    it('refuses them and changes nothing', function (bool $needsShop, Closure $change, DemoRole $role) {
        $user = User::factory()->demo($role)->create();
        [$method, $uri, $payload] = $change(...($needsShop ? shopOf($user) : []));
        $before = shopState();

        $this->actingAs($user)->json($method, $uri, $payload)
            ->assertForbidden()
            ->assertJsonPath('code', 'DEMO_RESTRICTED');

        expect(shopState())->toBe($before);
    })->with('changes refused to the demo customer and seller')->with([
        'demo customer' => DemoRole::Customer,
        'demo seller' => DemoRole::Vendor,
    ]);

    it('lets a real person make the same change', function (bool $needsShop, Closure $change) {
        $user = User::factory()->create();
        [$method, $uri, $payload] = $change(...($needsShop ? shopOf($user) : []));
        $before = shopState();

        $this->actingAs($user)->json($method, $uri, $payload)->assertSuccessful();

        expect(shopState())->not->toBe($before);
    })->with('changes refused to the demo customer and seller');

    it('refuses before looking up the record, however often it is tried', function () {
        $seller = User::factory()->demo(DemoRole::Vendor)->create();
        shopOf($seller);
        $this->actingAs($seller);

        $this->deleteJson('/api/vendor/products/999999/images/999999')->assertForbidden()->assertJsonPath('code', 'DEMO_RESTRICTED');

        // More often than a store may be registered in an hour.
        foreach (range(1, 6) as $attempt) {
            $this->postJson('/api/stores')->assertForbidden()->assertJsonPath('code', 'DEMO_RESTRICTED');
        }
    });

    it('lets them start a checkout', function (DemoRole $role) {
        $user = User::factory()->demo($role)->create();
        $store = Store::factory()->sellable()->create();
        variantInCartOf($user, $store, stock: 10, quantity: 1);
        fakeStripeSessions();

        $this->actingAs($user)
            ->postJson("/api/checkout/{$store->slug}", ['shipping_address' => shippingAddress()])
            ->assertSuccessful();

        $this->assertDatabaseHas('orders', ['user_id' => $user->id, 'store_id' => $store->id]);
    })->with([
        'demo customer' => DemoRole::Customer,
        'demo seller' => DemoRole::Vendor,
    ]);

    it('lets the demo seller change a photo\'s text and order, and the name of the account', function () {
        $seller = User::factory()->demo(DemoRole::Vendor)->create();
        [$product, $photo] = shopOf($seller);
        $this->actingAs($seller);

        $this->patchJson("/api/vendor/products/{$product->id}/images/{$photo->id}", ['alt_text' => 'A red mug', 'sort_order' => 3])->assertOk();
        $this->patchJson('/api/me', ['name' => 'Demo Seller'])->assertOk();

        expect($photo->fresh()->only('alt_text', 'sort_order'))->toBe(['alt_text' => 'A red mug', 'sort_order' => 3])
            ->and($seller->fresh()->name)->toBe('Demo Seller')
            ->and($product->fresh()->featured_status)->toBe(FeaturedStatus::None);
    });
});
