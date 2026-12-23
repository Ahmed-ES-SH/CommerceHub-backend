<?php

use App\Domain\Catalog\Enums\ProductStatus;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Identity\Models\User;
use App\Domain\Inventory\Models\InventoryMovement;
use App\Domain\Stores\Enums\StoreStatus;
use App\Domain\Stores\Models\Store;
use App\Support\Jobs\RevalidateStorefront;
use Database\Seeders\CatalogueSeeder;
use Database\Seeders\CategorySeeder;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake([RevalidateStorefront::class]);
});

function seedSampleCatalogue(): void
{
    test()->seed([CategorySeeder::class, CatalogueSeeder::class]);
}

describe('CatalogueSeeder', function () {
    it('creates every sample store with its status, theme and vendor owner', function () {
        seedSampleCatalogue();

        $stores = Store::query()->with('owner')->get()->keyBy('slug');

        expect($stores->keys()->sort()->values()->all())->toBe([
            'byte-bazaar',
            'copper-kettle',
            'moss-and-mortar',
            'northwind-knits',
            'paper-and-pine',
            'rusty-spoke',
            'salt-lane-tea',
        ]);

        foreach ([
            'northwind-knits' => StoreStatus::Active,
            'salt-lane-tea' => StoreStatus::Active,
            'copper-kettle' => StoreStatus::Active,
            'paper-and-pine' => StoreStatus::Active,
            'byte-bazaar' => StoreStatus::Active,
            'moss-and-mortar' => StoreStatus::Active,
            'rusty-spoke' => StoreStatus::Suspended,
        ] as $slug => $status) {
            expect($stores[$slug]->status)->toBe($status)
                ->and($stores[$slug]->owner->email)->toBe("{$slug}@seed.commercehub.test")
                ->and($stores[$slug]->owner->is_demo)->toBeTrue();
        }

        $copperKettle = require base_path('database/seeders/data/catalogue/copper-kettle.php');

        expect($stores['copper-kettle']->theme)->toEqual($copperKettle['theme']);
    });

    it('creates products with categories and variants with stock', function () {
        seedSampleCatalogue();

        $product = Product::query()->where('slug', 'merino-hoodie')->with(['category', 'variants'])->sole();

        expect($product->status)->toBe(ProductStatus::Active)
            ->and($product->featured_status->value)->toBe('approved')
            ->and($product->featured_at)->not->toBeNull()
            ->and($product->category->slug)->toBe('knitwear')
            ->and($product->variants)->toHaveCount(12);

        $variant = $product->variants->firstWhere('sku', 'NWK-101-1');

        expect($variant)->not->toBeNull()
            ->and($variant->attributes)->toEqual(['Color' => 'Oat', 'Size' => 'S'])
            ->and($variant->options_signature)->toBe('color:oat|size:s')
            ->and($variant->price_cents)->toBe(6400)
            ->and($variant->compare_at_price_cents)->toBe(7800)
            ->and($variant->position)->toBe(0)
            ->and($variant->on_hand)->toBe(4)
            ->and($variant->reserved)->toBe(0);

        expect(InventoryMovement::query()->where('variant_id', $variant->id)->sole())
            ->type->value->toBe('adjustment')
            ->on_hand_delta->toBe(4)
            ->note->toBe('Initial stock');

        expect(Product::query()->whereDoesntHave('variants')->exists())->toBeFalse()
            ->and(Product::query()->whereDoesntHave('category')->exists())->toBeFalse();
    });

    it('lists an active store products through the public endpoint', function () {
        seedSampleCatalogue();

        $copperKettle = require base_path('database/seeders/data/catalogue/copper-kettle.php');

        $response = $this->getJson('/api/stores/copper-kettle/products')->assertOk();

        expect($response->json('meta.total'))->toBe(count($copperKettle['products']))
            ->and(collect($response->json('data'))->pluck('slug'))->toContain('speckled-stoneware-mug')
            ->and($response->json('data.0.store.theme.primary_color'))->toBe($copperKettle['theme']['primary_color']);

        $this->getJson('/api/stores/rusty-spoke/products')
            ->assertNotFound()
            ->assertJsonPath('code', 'STORE_UNAVAILABLE');
    });

    it('adds nothing on a second run', function () {
        seedSampleCatalogue();

        $counts = [
            'users' => User::query()->count(),
            'stores' => Store::query()->count(),
            'products' => Product::query()->count(),
            'variants' => ProductVariant::query()->count(),
            'movements' => InventoryMovement::query()->count(),
        ];

        foreach ($counts as $count) {
            expect($count)->toBeGreaterThan(0);
        }

        $updatedAt = Product::query()->where('slug', 'merino-hoodie')->value('updated_at');
        $ownersUpdatedAt = User::query()->orderBy('id')->pluck('updated_at', 'id')->all();

        $this->travel(1)->minutes();
        $this->seed(CatalogueSeeder::class);

        expect([
            'users' => User::query()->count(),
            'stores' => Store::query()->count(),
            'products' => Product::query()->count(),
            'variants' => ProductVariant::query()->count(),
            'movements' => InventoryMovement::query()->count(),
        ])->toBe($counts)
            ->and(Product::query()->where('slug', 'merino-hoodie')->value('updated_at'))->toEqual($updatedAt)
            ->and(User::query()->orderBy('id')->pluck('updated_at', 'id')->all())->toEqual($ownersUpdatedAt);
    });

    it('marks an owner from an earlier run as a sample person and keeps the name and password', function () {
        seedSampleCatalogue();
        $owner = User::query()->where('email', 'northwind-knits@seed.commercehub.test')->sole();
        $owner->forceFill(['is_demo' => false, 'name' => 'Renamed owner'])->save();
        $password = $owner->password;

        $this->seed(CatalogueSeeder::class);

        expect($owner->fresh())
            ->is_demo->toBeTrue()
            ->name->toBe('Renamed owner')
            ->password->toBe($password);
    });

    it('leaves an existing store and product untouched', function () {
        $this->seed(CategorySeeder::class);

        $owner = User::factory()->create();
        $store = Store::factory()->active()->create([
            'owner_id' => $owner->id,
            'name' => 'Demo Store',
            'slug' => 'demo-store',
            'description' => 'Mine',
            'theme' => ['primary_color' => '#123456'],
        ]);
        $product = Product::factory()->for($store)->active()->create([
            'name' => 'My product',
            'slug' => 'my-product',
            'description' => 'Keep me',
        ]);

        $this->seed(CatalogueSeeder::class);

        expect($store->fresh())
            ->name->toBe('Demo Store')
            ->description->toBe('Mine')
            ->theme->toBe(['primary_color' => '#123456'])
            ->and($product->fresh())
            ->name->toBe('My product')
            ->description->toBe('Keep me')
            ->status->toBe(ProductStatus::Active)
            ->and($owner->fresh()->is_demo)->toBeFalse();

        expect(Store::query()->count())->toBe(8)
            ->and(Product::query()->count())->toBe(74);
    });
});
